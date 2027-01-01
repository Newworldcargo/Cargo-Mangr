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
  const code = symbol ? stripTypeScriptTypes(source).replace(/^export \{[^}]*\} from [^;]*;$/gm, '').replace(/^import [^;]*;$/gm, '').replace(/^export /gm, '')
    + '\nmodule.exports = ' + symbol : source;
  const module = { exports: {} };
  vm.runInNewContext(code, { module, ...bindings }, { filename: file });
  return module.exports;
}

function testIncidentReview(role) {
  const item = JSON.parse(fs.readFileSync(process.argv[3] + '.incident.' + role, 'utf8'));
  const { manifestItem } = load(role, 'dispatch.js');
  const { incidentEvent } = load(role, 'delivery-exceptions.js');
  const { incidentReview, ...legacy } = item;
  assert.equal(incidentReview.claimed, true);
  assert.equal(incidentReview.overdue, true);
  const parsed = manifestItem(role, item);
  assert.deepEqual({ ...parsed, incidentReview: null }, { ...manifestItem(role, legacy) });
  assert.deepEqual({ ...parsed.incidentReview }, {
    claimed: true, overdue: true, reviewBy: incidentReview.reviewBy,
  });
  assert.equal(parsed.actions.length, 0);
  assert.equal(incidentEvent(role, parsed, 'tender'), role === 'agent');
  console.log('PASS', role, 'incident hold and return authorization with and without review progress');
}

async function testOperator(role) {
  testIncidentReview(role);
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
  const requestId = fs.readFileSync(process.argv[3] + '.request', 'utf8');
  const requests = [
    ['get', '/api/v1/mobile/customer/dashboard', data.dashboard],
    ['post', base, data.saved, data.input],
    ['get', base, data.list],
    ['patch', base + '/' + id + '/default', data.default],
    ['delete', base + '/' + id],
    ['get', recovery, intent],
    ['get', recovery, { ...intent, status: 'failed', canRetry: undefined }],
    ['get', recovery, { ...intent, status: 'failed', canRetry: false }],
    ['get', recovery, { ...intent, status: 'failed', canRetry: true }],
    ['get', recovery, { ...intent, status: 'failed', invoiceId: 'other' }],
    ['get', recovery.replace(/intent$/, 'requests/' + requestId), intent],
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
  const isValidMobileMoneyPhone = customer('auth-flow.ts', 'isValidMobileMoneyPhone');
  const createInvoicePaymentRecovery = customer('invoice-payment-recovery.ts', 'createInvoicePaymentRecovery');
  let marker = null;
  const invoicePaymentStore = {
    getItemAsync: async () => marker,
    setItemAsync: async (_, value) => { marker = value; },
  };
  const session = { accountId: '1' };
  const billing = customer('laravel-billing-actions-adapter.ts', 'laravelBillingActionsRepository', {
    isValidMobileMoneyPhone, createInvoicePaymentRecovery, invoicePaymentStore, mobileEnv: { apiBaseUrl: 'https://test.invalid' },
  });
  assert.equal((await billing.savePaymentMethod('mobile', data.input)).id, id);
  const [saved] = await billing.listPaymentMethods();
  assert.equal(saved.phone, data.input.phone);
  assert.equal(saved.provider, data.input.provider);
  const payer = customer('saved-payer.ts', 'savedPayer', { isValidMobileMoneyPhone });
  assert.equal(payer(saved).phone, data.input.phone);
  assert.equal(payer(data.legacy).phone, '');
  assert.equal(payer().phone, '');
  assert.equal((await billing.setDefaultPaymentMethod(id))[0].isDefault, true);
  await billing.removePaymentMethod(id);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId, session), true);
  // A failed provider status alone never permits a second debit.
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId, session), true);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId, session), true);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId, session), false);
  assert.equal(await billing.hasInvoiceAttempt(intent.invoiceId, session), true);
  marker = JSON.stringify({ version: 1, invoiceId: intent.invoiceId, requestId, amountMinor: Number(intent.amount.amountMinor) });
  const result = await billing.confirmInvoicePayment({ session, method: 'mobile', checkOnly: true, invoice: { id: intent.invoiceId } });
  assert.equal(result.state, 'delayed');
  assert.equal(JSON.parse(marker).intentId, intent.id);
  assert.equal(requests.length, 0);
  console.log('PASS customer dashboard, saved methods and invoice recovery');
}

async function testFunding(trace) {
  const { walletApi } = load('agent', 'operator-wallet.js');
  const id = trace.purchase.id;
  const calls = [
    ['', undefined, trace.walletBefore],
    ['/purchases', trace.funding, trace.purchase],
    ['', undefined, trace.walletPending],
    ['/purchases/' + id + '/verify', {}, trace.credit],
    ['', undefined, trace.walletCredited],
  ];
  const wallet = walletApi('agent', async (url, body) => {
    const [path, expected, response] = calls.shift();
    assert.equal(url, '/mobile/agent/wallet' + path);
    assert.deepEqual(body && JSON.parse(JSON.stringify(body)), expected);
    return { status: 200, json: { data: response } };
  });
  const state = await wallet('fixture');
  assert.equal((await wallet('fixture', {
    state, amount: '10.00', phone: trace.funding.phone, requestId: trace.funding.requestId,
  })).id, id);
  const resumed = await wallet('fixture');
  assert.equal(resumed.purchasesEnabled, false);
  assert.equal((await wallet('fixture', { verify: resumed.pendingPurchase.id })).status, 'credited');
  assert.equal((await wallet('fixture')).availableMinor, 1000);
  assert.equal(calls.length, 0);
}

function operatorDispatch(role, clock, transport) {
  const { dispatchApi } = load(role, 'dispatch.js', {
    Date: clock,
    require(name) {
      assert.equal(name, './delivery-exceptions');
      return load(role, 'delivery-exceptions.js');
    },
  });
  return dispatchApi(role, transport);
}

function recoveryApi(role, clock, read) {
  return operatorDispatch(role, clock, async (url, body, token, verb) => {
    assert.equal(verb, 'GET');
    assert.equal(body, null);
    return { status: 200, json: { data: read(url) } };
  });
}

async function testRecovery(role, clock, item, body, result, activity) {
  const command = { kind: 'reconcile', item, action: body.action, after: 0, cancelled: () => false };
  const recover = page => recoveryApi(role, clock, url => {
    assert.equal(url, '/mobile/' + role + '/activity?after=0');
    return page;
  })('fixture', command);
  const match = await recover(activity);
  assert.equal(match.status, 'confirmed');
  assert.equal(match.receipt, result.receipt);
  assert.equal(match.revision, result.revision);
  assert.equal((await recover({ events: [], nextAfter: 0, hasMore: false })).status, 'unconfirmed');
  const change = patch => ({ ...activity, events: activity.events.map(event =>
    event.receipt === result.receipt ? { ...event, ...patch } : event) });
  assert.equal((await recover(change({ assignmentId: item.id + 100 }))).status, 'unconfirmed');
  assert.equal((await recover(change({ actor: 'dispatch' }))).status, 'changed');
  await assert.rejects(recover(change({ receipt: '' })), /Invalid receipt/);
}

// Only device storage persists across service instances. Losing a response
// after commit must leave a reminder, never a command to send again.
function deviceStore() {
  const values = new Map();
  return {
    async getItemAsync(key) { return values.get(key) ?? null; },
    async setItemAsync(key, value) { values.set(key, value); },
    async deleteItemAsync(key) { values.delete(key); },
  };
}

async function verifyRestart(open, id, receipt, status) {
  const other = await open('99999999');
  assert.equal((await other.pending()).length, 0);
  const resumed = await open();
  const pending = await resumed.pending();
  assert.equal(pending.length, 1);
  assert.equal(pending[0].id, id);
  await assert.rejects(resumed.finish(pending[0], true));
  const [batch] = await resumed.checkAll();
  const review = await resumed.check(id);
  assert.deepEqual({ ...batch.result }, { ...review.result });
  await assert.rejects(resumed.finish(batch.record, true));
  assert.equal(review.result.status, status);
  const evidence = status === 'shipment_evidence' ? review.result.evidence : review.result;
  assert.equal(evidence.receipt, receipt);
  await assert.rejects(resumed.finish(review.record, false));
  assert.equal((await resumed.pending()).length, 1);
  await resumed.finish(review.record, true);
  assert.equal((await resumed.pending()).length, 0);
}

async function operatorRestart(role, clock, item, trace, step) {
  const store = deviceStore();
  let writes = 0;
  function open(account = String(data[role].id)) {
    let closed = false;
    const dispatch = operatorDispatch(role, clock, async (url, body, token, verb) => {
      const prefix = '/mobile/' + role;
      if (verb === 'GET') {
        assert.equal(url, prefix + (writes ? '/activity?after=0' : '/assignments?page=1'));
        return { status: 200, json: { data: writes ? step.activity : step.manifest } };
      }
      assert.equal(verb, 'POST');
      assert.equal(url, prefix + '/assignments/' + item.id + '/actions');
      assert.deepEqual(JSON.parse(JSON.stringify(body)), step.body);
      writes++;
      closed = true;
      throw Error('App closed');
    });
    const { deliveryRecovery } = load(role, 'delivery-recovery.js', {
      require(name) {
        if (name === './delivery-exceptions') return load(role, 'delivery-exceptions.js');
        if (name === './dispatch') return load(role, 'dispatch.js', { Date: clock });
        assert.equal(name, './delivery-journal');
        return load(role, 'delivery-journal.js');
      },
    });
    return deliveryRecovery({ store, role, account, grant: '1', dispatch, token: 'fixture',
      scope: 'staging.example.test', cancelled: () => closed });
  }
  await assert.rejects(open().submit({
    item, action: step.body.action, reference: trace.label, confirmed: true,
  }), /App closed/);
  await verifyRestart(open, item.id, step.result.receipt, 'confirmed');
  assert.equal(writes, 1);
}

async function customerRestart(trace, proof, deliveryEvidence, exact) {
  const SecureStore = deviceStore();
  let writes = 0;
  function open(id = trace.profileId) {
    const client = {
      async get(url) {
        if (url === '/api/v1/profile') return { data: { id } };
        if (url === '/api/v1/mobile/customer/assignments/' + proof.id + '/confirmation?revision=' + proof.revision) {
          if (exact) return { data: trace.confirmation };
          throw Object.assign(Error('Missing'), { options: { status: 404 } });
        }
        if (url === '/api/v1/mobile/customer/dashboard')
          return { data: writes ? trace.completedDashboard : trace.dashboard };
        assert.equal(url, '/api/v1/shipments/' + proof.shipmentId + '/proof-of-delivery');
        return { data: trace.evidence };
      },
      async post(url, body) {
        assert.equal(url, '/api/v1/mobile/customer/assignments/' + proof.id + '/confirm');
        assert.deepEqual(JSON.parse(JSON.stringify(body)), trace.confirm);
        writes++;
        throw Error('App closed');
      },
    };
    const service = load('customer', 'customer-delivery-recovery.ts', {
      URL, SecureStore, deliveryEvidence, mobileEnv: { apiBaseUrl: 'https://staging.example.test' },
      getSessionToken: async () => 'fixture', createApiClient: () => client,
      deliveryJournal: load('customer', 'delivery-journal.ts', {}, 'deliveryJournal'),
      ...load('customer', 'customer-dashboard.ts', {}, '({ pendingReceipts, confirmReceipt })'),
    }, 'customerDeliveryRecovery');
    return service(() => false);
  }
  await assert.rejects((await open()).submit(proof, true), /App closed/);
  await verifyRestart(open, proof.id, trace.receipts[0].receipt, exact ? 'confirmed' : 'shipment_evidence');
  assert.equal(writes, 1);
  console.log('PASS customer recovery without repeated writes', exact ? 'exact receipt' : 'shipment evidence');
}

async function testDelivery(pricing) {
  const trace = JSON.parse(fs.readFileSync(process.argv[3] + '.' + pricing, 'utf8'));
  const base = '/api/v1/payments/invoices/' + trace.id;
  const calls = [
    ['get', base + '/intent', null],
    ['get', base + '/checkout', trace.checkout],
    ['post', '/api/v1/payments/intents', undefined, trace.payment],
    ['get', base + '/requests/' + trace.payment.idempotencyKey, trace.intent],
    ['get', '/api/v1/invoices/' + trace.id, trace.invoice],
    ['get', '/api/v1/mobile/customer/dashboard', trace.dashboard],
    ...trace.receipts.map(event => ['post', '/api/v1/mobile/customer/assignments/' + trace.assignment + '/confirm', event, trace.confirm]),
    ['get', '/api/v1/notifications', trace.notices],
    ['patch', '/api/v1/notifications/' + trace.notices[0].id + '/read', trace.read],
    ['post', '/api/v1/notifications/read-all', null],
  ];
  let savedMarker = null;
  const invoicePaymentStore = {
    getItemAsync: async () => savedMarker,
    setItemAsync: async (_, value) => { savedMarker = value; },
    deleteItemAsync: async () => { savedMarker = null; },
  };
  const transport = method => async (url, body, options) => {
    if (url === '/api/v1/payments/intents') {
      assert.equal(options.headers['Idempotency-Key'], trace.payment.idempotencyKey);
      assert.equal(JSON.parse(savedMarker).requestId, trace.payment.idempotencyKey);
    }
    const [verb, path, data, expected] = calls.shift();
    assert.equal(method, verb);
    assert.equal(url, path);
    assert.deepEqual(body && JSON.parse(JSON.stringify(body)), expected);
    if (data === undefined) throw Error('Simulate lost collection response');
    return { data };
  };
  const apiClient = { get: transport('get'), post: transport('post'), patch: transport('patch') };
  const openBilling = () => load('customer', 'laravel-billing-actions-adapter.ts',
    { apiClient, invoicePaymentStore, mobileEnv: { apiBaseUrl: 'https://test.invalid' },
      createInvoicePaymentRecovery: load('customer', 'invoice-payment-recovery.ts', {}, 'createInvoicePaymentRecovery'),
    }, 'laravelBillingActionsRepository');
  const input = {
    method: 'mobile', mobileMoney: { phone: trace.payment.phone },
    invoice: { id: String(trace.id), amount: { amount: trace.invoice.total.amountMinor / 100, currencyCode: 'ZMW' } },
    requestId: trace.payment.idempotencyKey, session: { accountId: '1' },
  };
  assert.equal((await openBilling().confirmInvoicePayment(input)).state, 'delayed');
  assert.equal(JSON.parse(savedMarker).requestId, input.requestId);
  assert.equal((await openBilling().confirmInvoicePayment({ ...input, checkOnly: true })).state, 'confirmed');
  assert.equal(savedMarker, null);

  const clock = class extends Date { static now() { return trace.clock; } };
  assert.equal(trace.steps.length, 6);
  await testFunding(trace);
  for (const step of trace.steps) {
    const { role, manifest, body, result, activity, ack } = step;
    const createDispatch = transport => operatorDispatch(role, clock, transport);
    const dispatch = createDispatch(async (url, payload, token, verb) => {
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
    await operatorRestart(role, clock, item, trace, step);
    const action = { kind: 'action', action: body.action, reference: trace.label, item };
    await dispatch('fixture', action);
    const requests = [];
    const lost = createDispatch(async (url, payload, token, verb) => {
      requests.push([verb, url]);
      if (verb === 'POST') {
        assert.deepEqual(JSON.parse(JSON.stringify(payload)), body);
        throw Error('Connection lost after commit');
      }
      return { status: 200, json: { data: activity } };
    });
    const recovered = await lost('fixture', action);
    assert.equal(recovered.receipt, result.receipt);
    assert.equal(recovered.actor, role);
    assert.deepEqual(requests, [
      ['POST', '/mobile/' + role + '/assignments/' + trace.assignment + '/actions'],
      ['GET', '/mobile/' + role + '/activity?after=0'],
    ]);
    await testRecovery(role, clock, item, body, result, activity);
    const { mergeActivity, acknowledge, activityReader } = load(role, 'work-dashboard.js');
    const inbox = mergeActivity({ scope: role + ":fixture", rows: [], after: 0 }, activity, role);
    const alerts = activity.events.filter(e => e.notification && e.actor !== role);
    assert.equal(inbox.unreadCount, alerts.length);
    const ids = alerts.map(e => e.receipt);
    assert.equal(acknowledge(inbox, ids).unreadCount, 0);
    if (ack) {
      const read = activityReader(role, async (path, body, token, verb) => {
        assert.equal(verb, 'POST');
        assert.equal(path, '/mobile/' + role + '/activity/read');
        assert.deepEqual([...body.receipts], ids);
        return { status: 200, json: { data: ack } };
      });
      const applyRead = await read('fixture', inbox, ids, () => false);
      assert.equal(applyRead(inbox).unreadCount, 0);
    }
    if (item.state === 'collected' || item.state === 'handover') {
      assert.equal(item.custodian, 'agent');
      const check = recoveryApi(role, clock, () => manifest);
      const issue = role === 'agent' ? 'damaged' : 'handover_failed';
      const draft = await check('fixture', { kind: 'exception', item, issue, cancelled: () => false });
      assert.equal(draft.status, 'draft');
      assert.equal(draft.stopSharing, true);
      assert.equal(draft.report.custodian, 'agent');
    }
  }
  const check = recoveryApi('driver', clock, url => {
    assert.equal(url, '/mobile/driver/assignments?page=1');
    return trace.awaiting;
  });
  const [presented] = await check('fixture', { kind: 'list', cancelled: () => false });
  const dispute = { kind: 'exception', issue: 'disputed_delivery', item: presented, cancelled: () => false };
  assert.equal((await check('fixture', dispute)).report.custodian, 'driver');
  const stale = { ...presented, revision: presented.revision - 1 };
  assert.equal((await check('fixture', { ...dispute, item: stale })).status, 'changed');
  const customer = load('customer', 'customer-dashboard.ts', { apiClient }, '({ customerDashboardQuery, confirmReceipt })');
  const { receipts } = await customer.customerDashboardQuery(1).queryFn();
  const proof = receipts.find(item => item.id === trace.assignment);
  const event = await customer.confirmReceipt(proof);
  assert.equal((await customer.confirmReceipt(proof)).receipt, event.receipt);
  const inbox = load('customer', 'laravel-notifications-adapter.ts', { apiClient }, 'laravelNotificationsRepository');
  const notices = await inbox.listNotifications();
  assert.equal(notices.length, 2);
  assert.ok(notices.every(n => n.unread && n.route === '/shipments/' + proof.shipmentId));
  assert.equal((await inbox.markRead(notices[0].id)).unread, false);
  await inbox.markAllRead();
  const documentUrl = '/api/v1/shipments/' + proof.shipmentId + '/proof-of-delivery-document';
  const proofUrl = '/api/v1/shipments/' + proof.shipmentId + '/proof-of-delivery';
  calls.push(['get', proofUrl, trace.evidence], ['get', documentUrl, trace.proofDocument], ['get', proofUrl, null]);
  const deliveryEvidence = load('customer', 'delivery-evidence.ts', { apiClient }, 'deliveryEvidence');
  await customerRestart(trace, proof, deliveryEvidence, true);
  await customerRestart(trace, proof, deliveryEvidence, false);
  const files = [];
  const download = load('customer', 'customer-document-export.ts', {
    apiClient, deliveryEvidence, featureFlags: { useLaravelShipments: true },
    fileService: { async saveTextFile(file) { files.push(file); return { ok: true, value: file }; } },
  }, 'exportProofOfDelivery');
  const shipment = { id: String(proof.shipmentId), reference: trace.label };
  assert.equal((await download(shipment)).status, 'downloaded');
  assert.equal((await download(shipment)).status, 'unavailable');
  assert.equal(files.length, 1);
  assert.ok(files[0].text.includes(event.receipt));
  assert.equal(files[0].filename, trace.proofDocument.filename);
  assert.equal(calls.length, 0);
  console.log('PASS', pricing, 'checkout, funding, six recovered actions, exception drafts, receipt replay, customer inbox and proof export');
}

async function testConversation(role) {
  const fixture = JSON.parse(fs.readFileSync(process.argv[3] + '.conversations', 'utf8'))[role];
  const customer = role === 'customer';
  const factory = load(role, customer ? 'delivery-conversations.ts' : 'delivery-conversations.js',
    {}, customer ? 'deliveryConversations' : undefined);
  const create = customer ? factory : factory.deliveryConversations;
  const id = fixture.history.assignmentId;
  const base = '/mobile/' + role + '/conversations';
  const replies = [
    [base, fixture.inbox],
    [base + '/' + id + '?after=0', fixture.history],
    [base + '/' + id + '/read', fixture.read],
    [base + '/' + id + '?after=0', fixture.replay],
  ];
  const chat = create(role, async (url, body) => {
    const [expected, response] = replies.shift();
    assert.equal(url, expected);
    if (url.endsWith('/read')) assert.deepEqual([...body.receipts], fixture.read.receipts);
    else assert.equal(body, undefined);
    return response;
  }, () => assert.fail('Unexpected send'), () => false);
  try {
    const inbox = await chat.list();
    assert.equal(inbox.items[0].unreadCount, 2);
    const thread = chat.thread(inbox.items[0].assignmentId);
    const history = await thread.refresh();
    await thread.acknowledge(history.messages.filter(m => m.unread).map(m => m.receipt));
    const replay = await thread.refresh({restart:true});
    assert.equal(replay.messages.length, 3);
    assert.ok(replay.messages.every(m => !m.unread));
    assert.equal(replies.length, 0);
    console.log('PASS', role, 'conversation history and private read replay');
  } finally { chat.dispose(); }
}

Promise.all([testOperator('agent'), testOperator('driver'), testCustomer(), testDelivery('signed'), testDelivery('manual'),
  ...['agent','driver','customer'].map(testConversation)]).catch(error => {
  console.error(error);
  process.exitCode = 1;
});
