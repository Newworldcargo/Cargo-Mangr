# ZRA fiscal integration — sandbox release

Status: application implementation available for isolated testing; NOT certified.
Production transmission is explicitly blocked in code. Capture and external
communication default to off. No official VSDC runtime or registered device has
been installed. Sandbox acceptance never changes real customer balances.

Deployment on 12 November 2026: the five additive module migrations were applied
and the admin module enabled. `enabled`, `capture_enabled`, and
`submissions_enabled` remain false. No device, fiscal document or submission was
created in production by this deployment. Existing billing records were retained.

## Failure queue and evidence

Fiscal status has Pending, Failed / needs attention, Accepted and Retried filters,
invoice-reference search and pagination. Opening a document shows a paginated
operation history: enqueue, dispatch, send, lookup, retry, worker failure,
recovery and committed acceptance. Each record identifies attempt number,
timestamps (UTC), initiating user where applicable, HTTP/result codes and a safe
explanation. Request fingerprints tie retries to the same payload. Exchange
requests and complete response bodies are encrypted in the evidence table and
are not exposed in HTML. Do not delete this table when cleaning Laravel jobs.

Recovery rules:
- Invalid local prerequisites are `blocked`, not repeatedly dispatched. Correct
  setup and use the authorized retry control; payloads remain immutable.
- Transport errors, malformed replies, inconsistent receipt identities and local
  acceptance failures are `uncertain`, never assumed to mean the sale failed.
- Status checks claim `checking` under a row lock, preventing overlapping checks
  and retry clicks. An operation identity prevents an old lookup from changing a
  newer lookup's state. Interrupted sends/checks become uncertain after five minutes.
- A confirmed not-found result after at least five minutes permits an explicit
  retry of the same request. Five fiscal send attempts is the default maximum;
  further action requires administrator investigation, not a new invoice number.
  A not-found response containing receipt data holds the request for review.
  Lookup confirmations must match the frozen invoice reference, and a late
  valid confirmation cancels a pending resend of that reference.
- Dispatch outages retain the request and wait five minutes before dispatching
  again. A dead worker has a dedicated failure callback as well as stale recovery.
- A database uniqueness constraint prevents one accepted fiscal receipt from
  being attached to two documents in the same environment/device.
- Acceptance and its confirmation evidence commit together. Failed accounting
  posting rolls acceptance back for reconciliation; sandbox never posts credits.
  Acceptance and document rendering check the same receipt fields. Staff can
  still open the submission history if the stored document snapshot is unreadable.

The scheduler and `zra` worker must both be monitored in deployment. Generic
Laravel failed-job retry must not be used to bypass these state checks. Evidence
records supplement queue infrastructure; they do not establish regulatory
certification or prove delivery when no response was received.

Evidence release validation: the combined ZRA and Billing regression run completed
187 tests / 1,010 assertions (186 passed, one optional browser test skipped).
Three subsequent focused checks passed, covering connection timeout evidence,
corrected blocked requests and corrupt payload holds. Tested failure cases also
include HTTP gateway errors, malformed confirmations, repeated jobs and lookup
clicks, stale workers, queue dispatch outages/backoff, attempt limits, duplicate
fiscal receipts, immutable retry requests, and branch-scoped evidence visibility.
Only migration `000005` was applied for this release. The live needs-attention
page rendered successfully and all external/capture switches remained false.

## Source contract

Reviewed ZRA VSDC API Specification v1.0.8:
https://www.zra.org.zm/wp-content/uploads/2026/05/VSDC-API-Specification-Document-v1.0.8.pdf

## Billing receipt presentation

Sales-module payment PDFs now show supplier/customer snapshot details, original
invoice services and tax summary, this payment's amount/method/reference/date,
and the recorded balance. Where credits exist, the historical cash-only balance
is labelled explicitly and the current credit-adjusted balance is separately dated.
Receipt time labels use the application's configured timezone.

After accepted fiscal metadata is available, the receipt references the original
invoice's SDC ID, returned `rcptNo`, MRC number, signature, internal data, publication
time and verification QR. It remains a payment acknowledgement, not another tax
invoice. Downloading receipts, including multiple instalments, never sends a sale.
Unverified, incomplete or corrupt metadata produces an unsigned acknowledgement;
sandbox evidence is explicitly labelled as not a tax invoice. Production documents
cannot use a sandbox verification link. QR images are generated locally with a
white background and four-module quiet zone, without remote image services.

Accepted invoice PDF downloads use frozen fiscal snapshots and bypass an earlier
unsigned PDF cache while retaining that original cached file. The original invoice
can display TAX INVOICE only for production acceptance with complete supplier name,
address and TPIN. This presentation gate is not regulatory certification.
The customer TPIN entered in invoice details now flows into the fiscal request;
conflicting snapshot/details TPINs are rejected instead of silently choosing one.

Validation: 202-test regression run, 201 passed / one optional browser test skipped,
plus 13 receipt-focused tests passed after layout changes. Generated the synthetic
sandbox receipt PDF, inspected its A4 rendering and decoded the QR from the rendered
PDF image to the exact verification URL. No live fiscal document was created.
Legacy shipment-payment receipts are not automatically linked to Billing invoices;
that bridge and live sandbox/ZRA print approval remain pending. Thermal receipt and
dedicated credit-note output are outside this A4 payment-receipt change.

The supplied functional brief is not an exact API contract:
- Initialize once per registered device and retain the returned data. Do not
  initialize before every sale. A lost initialization response requires review.
- A is standard VAT, B is MTV, C1 is exports, C2 is zero-rating LPO,
  C3 is zero-rated by nature, D is exempt, E is disbursement. Sync the actual
  codes/rates and obtain approval for NWC's mapping; never infer them from labels.
- `cisInvcNo` is the internal invoice reference; `rcptNo` is returned by ZRA.
  Preserve these plus `sdcId`, `rcptSign`, `intrlData`, publication date and QR URL.
  Do not fabricate or derive returned fiscal numbers from database IDs.
- Credit notes must reference the original fiscal receipt and device.
- Services need classification/UOM/tax mapping. NWC's customer-owned cargo is
  not automatically NWC inventory. MTV and stock certification requirements
  must be agreed with ZRA; never invent stock items to satisfy a checklist.
- An ordinary purchase order is not automatically a zero-rating authorization.
- Payment status and fiscal status are separate. Do not defer all invoicing
  until full payment or duplicate the sale for each instalment.

## Implemented

Modular Laravel implementation, additive migrations, encrypted initialization storage,
once-only setup with uncertain-response hold, reference-response history,
immutable encrypted snapshots of issued Billing invoices, duplicate protection,
permission and branch checks, audited credit requests using original tax values.
Credit drafts reserve amounts, including pending requests, to prevent
over-crediting. Only unsent drafts can be cancelled to release reservations.
Accepted production credits have an idempotent receivables ledger; sandbox
credits never post to it. No credit initiates a refund or changes original totals.

Admin screens provide branch-scoped documents, preparation, service mappings,
credit requests, setup, reference synchronization and reconciliation. Setup is
restricted to top administrators. Permissions distinguish view, manage and
credit approval; no roles receive new access automatically.

Sales requests are built from frozen Billing snapshots and synchronized reference
codes. Supported sandbox scope: ZMW services with explicitly registered service
mapping, A/C2/C3/D/E tax treatments where compatible with the original snapshot.
The service-registration checkbox is an operator acknowledgment, not remote proof.
USD/FX, MTV, exports, unsupported levies and ambiguous mappings are blocked.
No illustrative tax rates are installed as defaults.

The encrypted outbox owns a stable fiscal identity and immutable request. A
dedicated queue sends outside financial transactions. Lost replies and stopped
workers are held for invoice lookup. A retry requires a delayed explicit
not-found result and reuses the same request. Duplicate jobs do not resend
accepted documents. Accepted fiscal metadata is available on Billing documents;
sandbox documents are clearly labelled as not tax invoices.

HTTP is denied
except explicitly enabled numeric loopback; redirects and blind POST retries
are disabled. Production fiscal submission has no enabled path.

Run isolated tests: `vendor/bin/phpunit --filter Zra`.
Tests use SQLite and fake HTTP, never a real ZRA device.

Validation on 12 November 2026 (with the module enabled):
`vendor/bin/phpunit --filter 'Zra|SalesDocumentsTest|BillingNavigationTest|BillingLedgerTest'`
completed 177 tests / 950 assertions: 176 passed, one optional real-browser sales
test skipped. No failures. Syntax checks passed. Production read-only rendering
of the fiscal status and setup pages succeeded with the administrator account.
`zra:dispatch` confirmed submissions are disabled.

These results do not assert live ZRA acceptance, browser/thermal-print fidelity,
or regulatory certification. Discounted credit lines and credit quantities that
cannot exactly reproduce original amount/tax are deliberately blocked pending
an approved adjustment policy; do not replace the original fiscal reference.

## Sandbox setup and test sequence

1. Review/apply only `Modules/Zra/Database/Migrations`, then enable the module.
   Do not run unrelated pending production migrations. Keep all ZRA flags off.
2. Obtain the official package and registered sandbox TPIN, branch ID and serial.
   Install the isolated runtime using the deployment checks below. Server UUIDs,
   machine IDs and IP addresses are not substitutes for the registered serial.
3. Enable the sandbox connection. For LMS and VSDC running on the same host,
   add these settings to the LMS environment:

   ```dotenv
   ZRA_ENVIRONMENT=sandbox
   ZRA_ENABLED=true
   ZRA_BASE_URL=http://127.0.0.1:8099
   ZRA_ALLOW_LOOPBACK_HTTP=true
   ZRA_SUBMISSIONS_ENABLED=false
   ```

   The loopback URL keeps fiscal API calls on the host and bypasses Cloudflare.
   The public VSDC monitor serves the dashboard and metrics. For a remote
   runtime, use its approved HTTPS API URL and keep loopback HTTP disabled.
   In isolated test deployments, leave capture disabled and prepare each test
   invoice explicitly.
4. Open `/admin/zra/setup` as a top administrator. Save the sandbox device,
   initialize once, then synchronize codes and classifications. Never repeat
   initialization after an uncertain response without checking the device.
5. Register the actual service mappings with ZRA/VSDC separately. Prepare an
   issued ZMW test invoice, map each line, and review its frozen values.
6. Configure a durable connection with `ZRA_QUEUE_CONNECTION=database` (or an
   existing supported asynchronous driver), `ZRA_QUEUE=zra`, and a dedicated
   `queue:work database --queue=zra --tries=1 --timeout=60` worker. Queue
   retry-after/visibility must exceed the worker timeout. The application's
   scheduler runs `zra:dispatch` every minute; command limit defaults to 50.
7. Only then set `ZRA_SUBMISSIONS_ENABLED=true` for sandbox. Test an invoice,
   lookup after a lost response, full/partial credits, duplicate dispatch,
   worker restart and PDF metadata. Reconcile holds rather than resubmitting
   with a new number. Keep capture off until the issuance policy is approved.

## Remaining release gates

1. Obtain sandbox TPIN, branch ID, device serial and official VSDC package.
   Confirm the version-specific endpoints, service registration requirements,
   provisional/final invoice applicability and fiscal numbering with ZRA.
2. Validate reference labels, service registration and payloads against the actual
   sandbox version; fixtures cannot establish remote acceptance or certification.
3. Confirm tax-point, service tax treatment, LPO evidence, FX and levy policies.
   Implement approved unsupported cases before broad production activation.
4. Validate final TAX INVOICE/credit-note layouts, scannable QR, A4/PDF/thermal
   output and customer receipts against approved examples. The current shared
   Billing metadata block is not a certified tax invoice layout.
5. Add verified service registration/catalogue management and operational
   monitoring/alerts before unattended production operation.
8. Cover manual invoices AND legacy shipment billing without creating duplicate
   sales. The legacy shipment payment path is not integrated yet.
9. Run sandbox certification scenarios and concurrency/failure UAT, including
   duplicates, timeouts, multiple credits, FX, partial and mixed payments,
   existing invoices, stock-not-applicable and backup restore.
10. Only after sign-off: dedicated production device, production configuration,
    backup, reviewed additive migration, monitoring and controlled activation.
    Never automatically back-submit historical invoices or reuse sandbox keys.

## Runtime deployment

Requested root: `/home/newworldcargo/web/vsdc.newworldcargo.com`.
Keep the fiscal API, runtime files, and configuration on the private host.
The public Nginx virtual host serves the dashboard and aggregate metrics.

The template `Deployment/nwc-vsdc-sandbox.service` assumes a runnable Spring Boot
JAR, a vendor-approved Java runtime at `/usr/bin/java`, a dedicated unprivileged
`nwc-vsdc` account, and configuration supplied by ZRA. A WAR requires the approved
servlet container instead. v1.0.8 lists Java 1.8; verify against the actual package
before installing a runtime. Do not install an arbitrary latest Java version.

Layout:
- `releases/<version>/vsdc.jar`: checksum-verified vendor binary, immutable.
- `current`: selected release symlink; never overwrite a running binary.
- `config/sandbox.properties`: restricted vendor configuration, no Git secrets.
- `config/SANDBOX_VERIFIED`: operator sign-off after checking all outbound URLs
  and device identity are sandbox. A filename alone does not validate settings.
- `/var/lib/nwc-vsdc-sandbox`: persistent device/keys/state; encrypted backups.
- `/run/nwc-vsdc-sandbox`: temporary runtime files.

Bind only `127.0.0.1:8099`; check with `ss` after starting. Confirm local API
authentication support; a loopback port can still be reached by other local
processes. If the vendor supports caller authentication, configure it before
production. Never disable TLS verification for remote API communication.

Before activation create the dedicated service user, set root-owned application
files readable only by that group, and runtime state writable only by the service.
Keep supplier configuration and keys out of source control and web roots. Check
vendor logging does not expose keys or personal data before retaining journal
output; configure retention and access. Review backup/restore for both the VSDC
data store and Laravel fiscal records together. Never register a new device as
an automatic response to restoring a server.

Run `sh Deployment/preflight.sh`. After reviewing the actual package, install
the unit under `/etc/systemd/system/`, verify it, daemon-reload and start sandbox
explicitly. Test restart/persistence and resource usage before enabling at boot.
The template caps heap at 512 MB and total service memory at 768 MB; tune only
after observing the vendor runtime. No unit has been installed or started yet.

### Public sandbox monitor

`https://vsdc.newworldcargo.com/` serves the dashboard without a login. The
public metrics endpoint returns aggregate values for the dashboard. Tenant
identifiers and per-tenant invoice details stay on the private monitor at
`https://api.newworldcargo.com/vsdc-monitor/`, which uses HTTP Basic
authentication. LMS calls the local fiscal API on port 8099.

To deploy the public monitor, use an Nginx njs module built for the installed
Nginx version. Install `Deployment/nwc-vsdc-njs.conf` in
`/etc/nginx/modules-enabled/` and `Deployment/nwc-vsdc-public-metrics.js` in
`/etc/nginx/`. Install `Deployment/nwc-vsdc-http.conf` and
`Deployment/nwc-vsdc-https.conf` in `/etc/nginx/conf.d/`. Create the
`/var/www/nwc-vsdc-acme` webroot and issue the certificate for
`vsdc.newworldcargo.com` before enabling the HTTPS configuration. The HTTP
configuration serves renewal challenges and redirects browser traffic to HTTPS.
Run `nginx -t` before reloading.

The private monitor uses `Deployment/nginx.ssl.conf_vsdc-monitor` as a Hestia
include for the existing API host. Its password file lives at
`/etc/nginx/nwc-vsdc-monitor.htpasswd` and stays on the server.
