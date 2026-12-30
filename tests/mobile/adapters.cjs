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
  assert.equal((await billing.setDefaultPaymentMethod(id))[0].isDefault, true);
  await billing.removePaymentMethod(id);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId), true);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId), false);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId), true);
  assert.equal(requests.length, 0);
  console.log('PASS customer dashboard, saved methods and invoice recovery');
}

Promise.all([testOperator('agent'), testOperator('driver'), testCustomer()]).catch(error => {
  console.error(error);
  process.exitCode = 1;
});
