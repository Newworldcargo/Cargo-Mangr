// Run reviewed adapter code against disposable Laravel responses, with transport stubbed.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { createHash } = require('node:crypto');
const { stripTypeScriptTypes } = require('node:module');
const clients = require('./clients.json');
const root = process.argv[2];
const data = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));

function load(role, name, bindings = {}, symbol) {
  const [file, hash] = Object.entries(clients[role].files).find(([key]) => path.basename(key) === name);
  const source = fs.readFileSync(path.join(root, role, file), 'utf8').replace(/\r\n/g, '\n').trimEnd();
  assert.equal(createHash('sha256').update(source).digest('hex'), hash, 'Review changed ' + file);
  const code = symbol ? stripTypeScriptTypes(source).replace(/^import .*;$/gm, '').replace(/^export /gm, '')
    + '\nmodule.exports = ' + symbol : source;
  const module = { exports: {} };
  vm.runInNewContext(code, { module, ...bindings }, { filename: file });
  return module.exports;
}

async function testOperator(role) {
  const fixture = data[role];
  const board = load(role, 'work-dashboard.js').parseDashboard(fixture.dashboard, role, fixture.id);
  assert.equal(board.offers, 1);
  const request = async (url, body, token, method = 'GET') => {
    assert.equal(method, 'GET');
    assert.ok(!body);
    const prefix = '/mobile/' + role + '/';
    assert.ok(url.startsWith(prefix));
    return { status: 200, json: { data: fixture[url.slice(prefix.length)] } };
  };
  const list = load(role, 'dispatch.js').dispatchApi(role, request);
  const rows = await list('fixture', { kind: 'list', cancelled: () => false });
  assert.equal(rows[0].id, fixture['assignments?page=1'].items[0].id);
  const { walletApi, mergeStatement } = load(role, 'operator-wallet.js');
  const wallet = walletApi(role, request);
  const first = await wallet('fixture');
  const second = await wallet('fixture', { before: first.nextBefore });
  assert.equal(mergeStatement(first, second).entries.length, 51);
  // Both roles use the same review shape. Replay an isolated agent hold through both parsers.
  const review = JSON.parse(fs.readFileSync(process.argv[3] + '.review', 'utf8'));
  const held = await walletApi(role, async () => ({ status: 200, json: { data: review } }))('fixture');
  assert.equal(held.reviewPurchases.length, 1);
  assert.equal(held.purchasesEnabled, false);
  console.log('PASS', role, 'dashboard, manifest, statement pagination and review hold');
}

async function testCustomer() {
  const base = '/api/v1/payment-methods';
  const id = data.saved.id;
  const intent = JSON.parse(fs.readFileSync(process.argv[3] + '.intent', 'utf8'));
  const recovery = '/api/v1/payments/invoices/' + intent.invoiceId + '/intent';
  const requests = [
    ['get', '/api/v1/mobile/customer/dashboard', data.dashboard],
    ['post', base, data.saved, data.input],
    ['get', base, data.list],
    ['patch', base + '/' + id + '/default', data.default],
    ['delete', base + '/' + id],
    ['get', recovery, intent],
    ['get', recovery, { ...intent, status: 'failed' }],
    ['get', recovery, { ...intent, status: 'failed', invoiceId: 'other' }],
  ];
  const apiClient = {};
  for (const verb of ['get', 'post', 'patch', 'delete']) {
    apiClient[verb] = async (url, body) => {
      const [expected, route, result, input] = requests.shift();
      assert.equal(verb, expected);
      assert.equal(url, route);
      assert.deepEqual(body && JSON.parse(JSON.stringify(body)), input);
      return { data: result };
    };
  }
  const customer = (file, symbol, extras) => load('customer', file, { apiClient, ...extras }, symbol);
  await customer('customer-dashboard.ts', 'customerDashboardQuery')(1).queryFn();
  const isValidInternationalMobile = customer('auth-flow.ts', 'isValidInternationalMobile');
  const billing = customer('laravel-billing-actions-adapter.ts', 'laravelBillingActionsRepository', { isValidInternationalMobile });
  assert.equal((await billing.savePaymentMethod('mobile', data.input)).id, id);
  const [saved] = await billing.listPaymentMethods();
  assert.equal(saved.phone, data.input.phone);
  assert.equal(saved.provider, data.input.provider);
  const payer = customer('saved-payer.ts', 'savedPayer', { isValidInternationalMobile });
  assert.equal(payer(saved).phone, data.input.phone);
  assert.equal(payer(data.legacy).phone, '');
  assert.equal(payer().phone, '');
  assert.equal((await billing.setDefaultPaymentMethod(id))[0].isDefault, true);
  await billing.removePaymentMethod(id);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId), true);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId), false);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId), true);
  assert.equal(requests.length, 0);
  console.log('PASS customer dashboard, saved methods and invoice recovery');
}

async function testDelivery(pricing) {
  const trace = JSON.parse(fs.readFileSync(process.argv[3] + '.' + pricing, 'utf8'));
  const base = '/api/v1/payments/invoices/' + trace.id;
  const calls = [
    ['get', base + '/intent', null],
    ['get', base + '/checkout', trace.checkout],
    ['post', '/api/v1/payments/intents', undefined, trace.payment],
    ['get', base + '/intent', trace.intent],
    ['get', '/api/v1/invoices/' + trace.id, trace.invoice],
    ['get', '/api/v1/mobile/customer/dashboard', trace.dashboard],
    ...trace.receipts.map(event => ['post', '/api/v1/mobile/customer/assignments/' + trace.assignment + '/confirm', event, trace.confirm]),
  ];
  const transport = method => async (url, body) => {
    const [verb, path, data, expected] = calls.shift();
    assert.equal(method, verb);
    assert.equal(url, path);
    assert.deepEqual(body && JSON.parse(JSON.stringify(body)), expected);
    if (data === undefined) throw Error('Simulate lost collection response');
    return { data };
  };
  const apiClient = { get: transport('get'), post: transport('post') };
  const billing = load('customer', 'laravel-billing-actions-adapter.ts',
    { apiClient, MobileApiError: class extends Error {} }, 'laravelBillingActionsRepository');
  const input = {
    method: 'mobile', mobileMoney: { phone: trace.payment.phone },
    invoice: { id: String(trace.id), amount: { amount: trace.invoice.total.amountMinor / 100, currencyCode: 'ZMW' } },
    requestId: trace.payment.idempotencyKey,
  };
  assert.equal((await billing.confirmInvoicePayment(input)).state, 'delayed');
  assert.equal((await billing.confirmInvoicePayment({ ...input, checkOnly: true })).state, 'confirmed');

  const clock = class extends Date { static now() { return trace.clock; } };
  assert.equal(trace.steps.length, 6);
  for (const { role, manifest, body, result } of trace.steps) {
    const { dispatchApi } = load(role, 'dispatch.js', { Date: clock });
    const dispatch = dispatchApi(role, async (url, payload, token, verb) => {
      const prefix = '/mobile/' + role + '/assignments';
      if (verb === 'GET') {
        assert.equal(url, prefix + '?page=1');
        return { status: 200, json: { data: manifest } };
      }
      assert.equal(verb, 'POST');
      assert.equal(url, prefix + '/' + trace.assignment + '/actions');
      assert.deepEqual(JSON.parse(JSON.stringify(payload)), body);
      return { status: 200, json: { data: result } };
    });
    const list = await dispatch('fixture', { kind: 'list', cancelled: () => false });
    const item = list.find(entry => entry.id === trace.assignment);
    await dispatch('fixture', { kind: 'action', action: body.action, reference: trace.label, item });
  }
  const customer = load('customer', 'customer-dashboard.ts', { apiClient }, '({ customerDashboardQuery, confirmReceipt })');
  const { receipts } = await customer.customerDashboardQuery(1).queryFn();
  const proof = receipts.find(item => item.id === trace.assignment);
  const event = await customer.confirmReceipt(proof);
  assert.equal((await customer.confirmReceipt(proof)).receipt, event.receipt);
  assert.equal(calls.length, 0);
  console.log('PASS', pricing, 'checkout recovery, six custody actions and customer confirmation replay');
}

Promise.all([testOperator('agent'), testOperator('driver'), testCustomer(), testDelivery('signed'), testDelivery('manual')]).catch(error => {
  console.error(error);
  process.exitCode = 1;
});
