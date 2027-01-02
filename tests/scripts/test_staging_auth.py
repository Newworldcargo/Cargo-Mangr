import contextlib
import io
import json
import runpy
import re
import sys
import unittest
from pathlib import Path
from unittest.mock import patch, Mock

runner = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/staging-auth.py'))
scope = runner['main'].__globals__


class StagingRunnerTest(unittest.TestCase):
    def setUp(self):
        self.account = {'uid': '44', 'email': 'login@example.invalid',
                        'customer': True, 'driver': True, 'agent': True, 'smtp': True}

    def test_default_never_asks_for_credentials_or_changes_password(self):
        secret, sessions, reset, probe = Mock(), Mock(), Mock(), Mock()
        output = io.StringIO()
        with patch.dict(scope, preflight=Mock(), enrolled_user=Mock(return_value=self.account),
                        secret=secret, sessions=sessions, otp_reset=reset, probe=probe), \
                patch.object(sys, 'argv', ['runner']), contextlib.redirect_stdout(output):
            runner['main']()
        probe.assert_called_once()
        secret.assert_not_called()
        sessions.assert_not_called()
        reset.assert_not_called()
        self.assertIn('PENDING', output.getvalue())

    def test_multiple_users_and_missing_access_fail_closed(self):
        call = Mock(return_value=Mock(returncode=2))
        with patch.dict(scope, run=call), contextlib.redirect_stdout(io.StringIO()):
            with self.assertRaisesRegex(runner['Stop'], 'user-id'):
                runner['enrolled_user'](None, ['driver'])
            self.account['driver'] = False
            call.return_value = Mock(returncode=0, stdout=json.dumps(self.account))
            with self.assertRaisesRegex(runner['Stop'], 'driver access'):
                runner['enrolled_user'](44, ['driver'])
            runner['enrolled_user'](44, ['customer'])
            self.assertEqual(call.call_args.kwargs['body'], '44')

    def test_role_selection_keeps_password_out_of_argv_and_output(self):
        call = Mock(return_value=Mock(returncode=0, stdout='PASS driver'))
        output = io.StringIO()
        account = dict(self.account, password='private-input')
        with patch.dict(scope, run=call, customer=Mock(side_effect=AssertionError)), \
                contextlib.redirect_stdout(output):
            runner['sessions'](account, ['driver'])
        self.assertEqual(call.call_args.args, ('php', 'scripts/mobile-auth-smoke.php', '--stdin', 'driver'))
        self.assertEqual(list(json.loads(call.call_args.kwargs['body'])), ['driver'])
        self.assertNotIn(account['password'], output.getvalue())
        self.assertNotIn(account['email'], output.getvalue())

    def test_reset_requires_separate_invocation(self):
        with patch.object(sys, 'argv', ['runner', '--sessions', '--otp-reset', 'driver']):
            with self.assertRaisesRegex(runner['Stop'], 'separately'):
                runner['main']()

    def test_only_named_dashboard_methods_are_exempted(self):
        source = 'map "$request_method:$request_uri" $nwc_staging_auth {\n    default "NWC Staging";\n}\n'
        rendered, _ = runner['render'](source, '8.8.8.8')
        rules = re.findall(r'^\s*~(\S+) (\S+);', rendered, re.M)

        def gate(method, path, host='staging.newworldcargo.com'):
            key = host+':'+method+':/api/v1/'+path
            return next((value for pattern, value in rules if re.match(pattern, key)), None)

        file_id = 'e81189ec-0f65-45ad-8220-31c19edb9eda'
        for path in ('notifications/preferences', 'saved-places', 'recipients', 'reference-data'):
            self.assertEqual('$nwc_staging_customer_gate', gate('GET', path))
            self.assertIsNone(gate('POST', path))
            self.assertIsNone(gate('GET', path, 'newworldcargo.com'))
        for path in ('bookings/4/cancel', 'bookings/4/cancellation-feedback'):
            self.assertEqual('$nwc_staging_customer_gate', gate('POST', path))
            self.assertIsNone(gate('GET', path))
            self.assertIsNone(gate('POST', path, 'newworldcargo.com'))
        self.assertIsNone(gate('POST', 'bookings/0/cancel'))
        self.assertIsNone(gate('POST', 'bookings/4/approve'))
        for path in ('shipment-drafts/2', 'shipment-drafts/2/submission',
                     f'shipment-drafts/requests/{file_id}'):
            self.assertEqual('$nwc_staging_customer_gate', gate('GET', path))
            self.assertIsNone(gate('POST', path))
            self.assertIsNone(gate('GET', path, 'newworldcargo.com'))
        self.assertEqual('$nwc_staging_customer_gate', gate('PUT', 'shipment-drafts/2'))
        self.assertIsNone(gate('PUT', 'shipment-drafts/2/submission'))
        self.assertIsNone(gate('GET', 'shipment-drafts/requests/invalid'))
        for method,path in [('POST','files/upload-intents'), ('PUT',f'files/{file_id}/content'),
                            ('POST',f'files/{file_id}/complete')]:
            self.assertEqual('$nwc_staging_customer_gate', gate(method, path))
            self.assertIsNone(gate(method, path, 'newworldcargo.com'))
            self.assertIsNone(gate('GET', path))
            self.assertIsNone(gate(method, path+'?test=1'))
            self.assertIsNone(gate(method, path+'/extra'))
        self.assertIsNone(gate('PUT','files/invalid/content'))
        self.assertIsNone(gate('POST',f'files/{file_id}/content'))
        self.assertIsNone(gate('GET',f'files/{file_id}/download'))
        for role in ('customer', 'agent', 'driver'):
            expected = '$nwc_staging_customer_gate' if role == 'customer' else 'off'
            thread = f'mobile/{role}/conversations'
            for path in (thread, thread+'?before=42', thread+'/42?after=0'):
                self.assertEqual(expected, gate('GET', path))
            self.assertEqual(expected, gate('POST', thread+'/42'))
            self.assertEqual(expected, gate('POST', thread+'/42/read'))
            self.assertIsNone(gate('GET', thread+'/42/read'))
            self.assertIsNone(gate('POST', thread+'/42/read?after=0'))
            self.assertIsNone(gate('POST', thread+'/42/read', 'newworldcargo.com'))
            for path in (thread, thread+'/0', thread+'/42?after=0', thread+'/42/staff'):
                self.assertIsNone(gate('POST', path))
            self.assertIsNone(gate('POST', thread+'/42', 'newworldcargo.com'))
            self.assertIsNone(gate('DELETE', thread+'/42'))
        for role in ('agent', 'driver'):
            self.assertEqual('off', gate('POST', f'mobile/{role}/activity/read'))
            self.assertIsNone(gate('GET', f'mobile/{role}/activity/read'))
            path = f'mobile/{role}/assignments/17/incidents'
            self.assertEqual('off', gate('POST', path))
            self.assertIsNone(gate('GET', path))
            self.assertIsNone(gate('POST', path, 'newworldcargo.com'))
        for path in ('support/cases', 'support/cases/4/evidence', 'returns', 'returns/1/cancel',
                     'pickups/1/cancel', 'shipments/2/actions'):
            self.assertEqual('$nwc_staging_customer_gate', gate('POST', path))
            self.assertIsNone(gate('DELETE', path))
        for verb, path in [('POST', 'notifications/read-all'), ('PATCH', 'notifications/abc-123/read'),
                           ('GET', 'shipments/2/proof-of-delivery'), ('GET', 'shipments/2/proof-of-delivery-document')]:
            self.assertEqual('$nwc_staging_customer_gate', gate(verb, path))
            self.assertIsNone(gate('DELETE', path))
            self.assertIsNone(gate(verb, path, 'newworldcargo.com'))
        for path in ('support/cases/4', 'returns/3', 'pickups/current'):
            self.assertEqual('$nwc_staging_customer_gate', gate('GET', path))
            self.assertIsNone(gate('POST', path))
        self.assertEqual('off', gate('POST', 'mobile/agent/assignments/17/actions'))
        self.assertEqual('off', gate('GET', 'mobile/driver/assignments?page=2'))
        self.assertEqual('off', gate('GET', 'mobile/driver/wallet'))
        self.assertEqual('off', gate('POST', 'mobile/agent/wallet/purchases'))
        self.assertIsNone(gate('POST', 'mobile/customer/wallet/purchases'))
        self.assertIsNone(gate('POST', 'mobile/driver/wallet'))
        self.assertEqual('$nwc_staging_customer_gate', gate('GET', 'bookings?per_page=50'))
        self.assertEqual('$nwc_staging_customer_gate', gate('POST', 'mobile/customer/assignments/4/confirm'))
        self.assertIsNone(gate('GET', 'mobile/driver/dashboard', 'newworldcargo.com'))
        self.assertIsNone(gate('GET', 'mobile/driver/assignments/17/actions'))
        for op in ('watch','snapshot','unwatch','start','renew','update','end'):
            for role in ('customer','agent','driver','dispatch'):
                path = f'mobile/{role}/assignments/2/location/live/{op}'
                expected = None
                if op in ('watch','snapshot','unwatch'):
                    if role == 'customer': expected = '$nwc_staging_customer_gate'
                elif role in ('agent','driver'):
                    expected = 'off'
                self.assertEqual(expected, gate('POST', path))
                self.assertIsNone(gate('GET', path))
                self.assertIsNone(gate('POST', path+'?test=1'))
        for role in ['agent','driver','customer','dispatch']:
            check = f'mobile/{role}/matching/check-in'
            self.assertEqual('off' if role in ('agent','driver') else None,gate('POST',check))
            self.assertIsNone(gate('GET',check))
            self.assertIsNone(gate('POST',check+'?other=1'))
            capability = f'mobile/{role}/matching/capability'
            self.assertEqual('off' if role in ('agent','driver') else None,gate('GET',capability))
            self.assertIsNone(gate('POST',capability))
            self.assertIsNone(gate('GET',capability+'?x=1'))
            self.assertIsNone(gate('GET',capability,'newworldcargo.com'))
            for op in ('start','end','renew','anything'):
                path = f'mobile/{role}/matching/consent/{op}'
                expected = 'off' if role in ('agent','driver') and op in ('start','end') else None
                self.assertEqual(expected,gate('POST',path))
                self.assertIsNone(gate('GET',path))
                self.assertIsNone(gate('POST',path+'?x=1'))
                self.assertIsNone(gate('POST',path,'newworldcargo.com'))
        self.assertIsNone(gate('GET', 'mobile/customer/current-stop'))
        for role in ['driver', 'agent']:
            self.assertEqual('off', gate('GET', f'mobile/{role}/current-stop'))
            self.assertIsNone(gate('POST', f'mobile/{role}/current-stop'))
            for op in ('start', 'end'):
                self.assertEqual('off', gate('POST', f'mobile/{role}/current-stop/{op}'))
                self.assertIsNone(gate('GET', f'mobile/{role}/current-stop/{op}'))
            self.assertEqual('off', gate('POST', f'mobile/{role}/assignments/1/location/reply'))
            self.assertIsNone(gate('GET', f'mobile/{role}/assignments/1/location/reply'))
        for op in ['read', 'request']:
            self.assertEqual('$nwc_staging_customer_gate', gate('POST', 'mobile/customer/assignments/1/location/'+op))
            self.assertIsNone(gate('POST', 'mobile/dispatch/assignments/1/location/'+op))
        self.assertIsNone(gate('POST', 'mobile/customer/assignments/1/location/reply'))
        self.assertEqual('off', gate('POST', 'mobile/driver/realtime/token'))
        self.assertEqual('$nwc_staging_customer_gate', gate('POST', 'mobile/customer/realtime/token'))
        self.assertIsNone(gate('GET', 'mobile/driver/realtime/token'))
        self.assertIsNone(gate('POST', 'mobile/admin/realtime/token'))
        self.assertIsNone(gate('PATCH', 'profile'))
        summary = 'shipments/42/payments'
        self.assertEqual('$nwc_staging_customer_gate', gate('GET', summary))
        self.assertIsNone(gate('GET', summary, 'newworldcargo.com'))
        for method in ('POST', 'PATCH', 'DELETE'):
            self.assertIsNone(gate(method, summary))
        for path in ('shipments/0/payments', 'shipments/abc/payments', summary+'?x=1', summary+'/checkout'):
            self.assertIsNone(gate('GET', path))
        self.assertIsNone(gate('POST', summary+'/checkout'))
        lookup = 'payments/invoices/2/requests/' + file_id
        self.assertIsNone(gate('GET', lookup + '?extra=1'))
        self.assertIsNone(gate('GET', lookup[:-1]))
        for path in (lookup, 'invoices/2/receipt-document', 'wallet', 'wallet/transactions',
                     'payments/invoices/2/intent', 'payments/invoices/2/checkout', 'payments/intents/ab12-cd34'):
            self.assertEqual('$nwc_staging_customer_gate', gate('GET', path))
            self.assertIsNone(gate('POST', path))
        self.assertEqual('$nwc_staging_customer_gate', gate('POST', 'payments/intents'))
        self.assertIsNone(gate('GET', 'payments/intents'))
        self.assertEqual('off', gate('POST', 'payments/lipila/webhook'))
        self.assertIsNone(gate('GET', 'payments/lipila/webhook'))
        self.assertIsNone(gate('POST', 'payments/lipila/webhook','admin.newworldcargo.com'))
        for verb, path in [('GET','payment-methods'),('POST','payment-methods'),
                           ('PATCH','payment-methods/1/default'),('DELETE','payment-methods/1')]:
            self.assertEqual('$nwc_staging_customer_gate',gate(verb,path))
            self.assertIsNone(gate(verb,path,'admin.newworldcargo.com'))
        self.assertIsNone(gate('POST','payment-methods/1/default'))
        self.assertIsNone(gate('DELETE','payment-methods'))
        self.assertIsNone(gate('POST', 'wallet/top-ups'))
        self.assertIsNone(gate('GET', 'payments/intents/ab12/refund'))
        self.assertIsNone(gate('POST', 'mobile/customer/assignments/1/actions'))
        receipt = 'mobile/customer/assignments/1/confirmation?revision=7'
        self.assertEqual('$nwc_staging_customer_gate', gate('GET', receipt))
        self.assertIsNone(gate('POST', receipt))
        self.assertIsNone(gate('GET', receipt, 'admin.newworldcargo.com'))
        self.assertIsNone(gate('GET', receipt + '&revision=8'))
        self.assertIsNone(gate('GET', receipt.replace('customer', 'driver')))

    def test_browser_probe_requires_laravel_login_and_rejects_open_dashboard(self):
        def browser(path, browser):
            if path.startswith('/livewire/livewire.js?'):
                return 200, ('', False), ''
            if path == '/en/admin/login':
                return 200, ('', True), ''
            return 302, ('https://staging.newworldcargo.com/admin/login', False), ''
        with patch.dict(scope, request=browser):
            runner['probe_browser']()

        def blocked_script(path, **kwargs):
            if path.startswith('/livewire/'):
                return 401, ('', False), 'Basic realm="NWC Staging"'
            return browser(path, **kwargs)

        with patch.dict(scope, request=blocked_script):
            with self.assertRaises(runner['Stop']):
                runner['probe_browser']()
        with patch.dict(scope, request=lambda path, browser: (200, ('', False), '') if path == '/admin/dashboard'
                        else (302, ('https://staging.newworldcargo.com/admin/login', False), '')):
            with self.assertRaises(runner['Stop']):
                runner['probe_browser']()

    def test_no_implicit_removal_of_network_restrictions(self):
        source = 'map "$request_method:$request_uri" $nwc_staging_auth {\n    default "NWC Staging";\n}\n'
        with self.assertRaises(runner['Stop']):
            runner['render'](source, None)
        restricted, _ = runner['render'](source, '8.8.8.8')
        with self.assertRaises(runner['Stop']):
            runner['render'](runner['original'](restricted), None)


if __name__ == '__main__':
    unittest.main()
