const {chromium, expect} = require(process.env.PLAYWRIGHT_MODULE || '@playwright/test');
const assert = require('assert/strict');
const {spawnSync} = require('child_process');

(async () => {
    const base = process.env.NWC_SALES_TEST_URL;
    assert(base?.startsWith('http://127.0.0.1:'));
    const browser = await chromium.launch({args: ['--no-sandbox']});
    try {
        for (const width of [1440, 390]) {
            const page = await browser.newPage({viewport: {width, height: 1000}});
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            page.on('dialog', dialog => dialog.accept());
            await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
            const open = async path => {
                const response = await page.goto(base + path);
                assert.equal(response.status(), 200, (await page.locator('body').innerText()).slice(0,2000));
                await page.locator('.preloader').waitFor({state: 'hidden', timeout: 10000});
            };
            await open('/reports');
            await expect(page.getByRole('link', {name: /Monthly Customer Care/})).toBeVisible();
            await page.screenshot({path: `/tmp/nwc-reports-directory-${width}.png`});
            const fixtures = [
                ['customer-care', 'contact', {market: 'Zambia', cargo_mode: 'Air', entry_type: 'Reminder', channel: 'Phone'}],
                ['customer-care', 'case', {entry_type: 'Complaint', issue: 'Delivery date enquiry', resolved_date: '2026-10-21', resolution: 'Customer updated'}],
                ['customer-care', 'arrival', {market: 'Zambia', cargo_mode: 'Air', batch_ref: 'BATCH-1'}],
                ['copperbelt-deliveries', 'trip', {driver_id: {label: 'Test Driver'}, vehicle: 'TEST-001', route: 'Lusaka - Kitwe', resolved_date: '2026-10-21'}],
                ['copperbelt-deliveries', 'delivery', {destination: 'Kitwe', cargo_mode: 'Air', trip_ref: `trip-${width}`, status: 'Delivered', pod_ref: 'POD-001'}],
                ['storage-fees', 'storage', {invoice_ref: 'INV-001', destination: 'Kitwe', cargo_mode: 'Sea', entry_type: 'Billed', currency: 'USD', amount: '125.50'}],
            ];
            for (const [report, kind, values] of fixtures) {
                await open(`/reports/${report}/register/${kind}/create`);
                await page.locator('#branch_id').selectOption({label: 'Test Lusaka'});
                await page.locator('#event_date').fill('2026-10-20');
                await page.locator('#reference').fill(`${kind}-${width}`);
                if (await page.locator('#customer-search').count()) {
                    await page.locator('#customer-search').fill('Test Customer');
                    await expect(page.locator('#customer-results button')).toHaveCount(1);
                    await page.locator('#customer-search').press('ArrowDown');
                    await page.keyboard.press('Enter');
                    await expect(page.locator('#customer-feedback')).toHaveText('Customer selected.');
                }
                for (const [field, value] of Object.entries(values)) {
                    const input = page.locator(`#${field}`);
                    if (await input.evaluate(element => element.tagName === 'SELECT')) await input.selectOption(value);
                    else await input.fill(value);
                }
                if (kind === 'contact') await page.screenshot({path: `/tmp/nwc-reports-entry-${width}.png`});
                if (kind === 'delivery') {
                    await page.locator('#pod_ref').fill('');
                    await page.getByRole('button', {name: 'Save entry'}).click();
                    await expect(page.getByRole('alert')).toContainText('Proof of delivery reference');
                    await expect(page.locator('#reference')).toHaveValue(`delivery-${width}`);
                    await page.locator('#pod_ref').fill('POD-001');
                }
                await page.getByRole('button', {name: 'Save entry'}).click();
                await expect(page).toHaveURL(new RegExp(`/reports/${report}\\?`));
                await expect(page.getByRole('status')).toContainText('Entry saved.');
                await expect(page.locator('section.report-no-print tbody')).toContainText(`${kind}-${width}`);
                if (kind === 'case') {
                    await page.getByRole('link', {name: `case-${width}`, exact: true}).click();
                    await expect(page.locator('dl')).toContainText('Customer updated');
                    await expect(page.getByRole('heading', {name: 'History'})).toBeVisible();
                }
            }
            for (const report of ['customer-care', 'copperbelt-deliveries', 'storage-fees']) {
                await open(`/reports/${report}?month=2026-10&currency=USD`);
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2);
                assert.equal(overflow, false, `${report} overflow at ${width}`);
                await page.screenshot({path: `/tmp/nwc-reports-${report}-${width}.png`});
                const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', {name: 'Export CSV'}).click()]);
                assert(download.suggestedFilename().endsWith('.csv'));
                if (width === 1440) {
                    await page.emulateMedia({media: 'print'});
                    const logo = page.locator('.operational-report img[alt="New World Cargo"]');
                    await expect(logo).toBeVisible();
                    assert(await logo.evaluate(img => img.naturalWidth > 0));
                    const path = `/tmp/nwc-reports-${report}.pdf`;
                    await page.pdf({path, printBackground: true, preferCSSPageSize: true});
                    const text = spawnSync('gs', ['-q', '-dBATCH', '-dNOPAUSE', '-sDEVICE=txtwrite', '-sOutputFile=-', path], {encoding: 'utf8'});
                    assert.equal(text.status, 0);
                    assert(text.stdout.includes('October 2026'));
                    if (report === 'storage-fees') assert(text.stdout.includes('125.50'));
                    await page.emulateMedia({media: 'screen'});
                }
            }
            assert.deepEqual(errors, []);
            await page.close();
            console.log(`PASS ${width}px: directory, six real register saves, keyboard customer selection, required POD validation, summaries, exports, no overflow or JS errors`);
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
