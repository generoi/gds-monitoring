import { expect, test, type Page } from '@playwright/test';
import { lines, setup } from './wp';

/**
 * Visitors' browsers sending the errors the site's own scripts throw and the
 * files they fail to load: each seen on 3 page views is reported once; an
 * inline script's error is not, nor a file that is on the server. Requests
 * the site's CSP blocks, the same way.
 */
test.describe.configure({ mode: 'serial' });
test.use({
    userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
});

function testPage(param = 'gds_e2e_throw'): string {
    const url = new URL(setup().page);
    url.searchParams.set(param, '1');
    return url.toString();
}

const throwingPage = () => testPage();

/**
 * Six page views. Each sends its errors in one beacon as it's left; a beacon
 * sent while the page unloads may not show as a request here, so each is
 * told it's being left (pagehide) while it's still open.
 */
async function visit(page: Page, url: string): Promise<void> {
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'webdriver', { get: () => false });
    });
    for (let i = 0; i < 6; i++) {
        await page.goto(url);
        await page.waitForLoadState('load');
        const sent = page.waitForRequest((request) => request.url().includes('gds-monitoring-js-error'));
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
        await sent;
    }
}

test('an error a site script throws and a missing script are reported once', async ({ page }) => {
    await visit(page, throwingPage());

    await expect.poll(() => lines().sort()).toEqual([
        expect.stringMatching(/^gds-monitoring: report js blog 1: TypeError: .+ at plugins\/gds-monitoring\/tests\/e2e\/throws\.js:3$/),
        'gds-monitoring: report js blog 1: missing file at plugins/gds-monitoring/tests/e2e/gone.js',
    ]);
});

test('a script on the server that failed to load is not reported', async ({ page }) => {
    const url = throwingPage();
    await page.route('**/tests/e2e/throws.js', (route) => route.abort());

    await visit(page, url);

    await expect.poll(lines).toEqual([
        'gds-monitoring: report js blog 1: missing file at plugins/gds-monitoring/tests/e2e/gone.js',
    ]);
});

test('a request the CSP blocked is reported once; a report-only one apart', async ({ page }) => {
    await visit(page, testPage('gds_e2e_csp'));

    await expect.poll(() => lines().sort()).toEqual([
        'gds-monitoring: report csp blog 1: img-src blocked https://blocked.invalid',
        'gds-monitoring: report csp blog 1: media-src blocked blob:',
        'gds-monitoring: report csp-report-only blog 1: img-src blocked https://allowed.invalid',
        'gds-monitoring: report csp-report-only blog 1: img-src blocked https://blocked.invalid',
    ]);
});

test('an inline handler the CSP blocked is reported by the function it calls', async ({ page }) => {
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'webdriver', { get: () => false });
        const counted = window as unknown as { gdsE2eViolations: string[]; gdsE2eBeacons: string[] };
        counted.gdsE2eViolations = [];
        counted.gdsE2eBeacons = [];
        document.addEventListener('securitypolicyviolation', (event) => {
            counted.gdsE2eViolations.push(event.effectiveDirective);
        });
        const send = navigator.sendBeacon.bind(navigator);
        navigator.sendBeacon = (url, data) => {
            if (data instanceof Blob) data.text().then((text) => counted.gdsE2eBeacons.push(text));
            return send(url, data);
        };
    });
    const beacons: string[] = [];
    for (let i = 0; i < 6; i++) {
        const response = await page.goto(testPage('gds_e2e_inline'));
        expect(response?.headers()['content-security-policy']).toContain("'nonce-gdse2e'");
        await page.waitForLoadState('load');
        // The violation is dispatched after the click, as a task of its own;
        // the beacon's listener was added first, so it has run by then.
        await page.click('#gds-e2e-inline');
        await expect.poll(
            () => page.evaluate(() => (window as unknown as { gdsE2eViolations: string[] }).gdsE2eViolations),
            { timeout: 5_000 },
        ).toContain('script-src-attr');
        const sent = page.waitForRequest((request) => request.url().includes('gds-monitoring-js-error'));
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
        await sent;
        beacons.push(...await page.evaluate(async () => {
            const counted = window as unknown as { gdsE2eBeacons: string[] };
            await new Promise((resolve) => setTimeout(resolve, 50));

            return counted.gdsE2eBeacons;
        }));
    }

    await expect.poll(lines, { message: `beacons sent: ${beacons.join(' ')}` }).toEqual([
        'gds-monitoring: report csp blog 1: script-src-attr blocked inline handler gform.submission.handleButtonClick',
    ]);
});

test('an older browser without Object.groupBy sends no beacons', async ({ page }) => {
    const url = throwingPage();
    let beacons = 0;
    page.on('request', (request) => {
        if (request.url().includes('gds-monitoring-js-error')) beacons++;
    });
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'webdriver', { get: () => false });
        delete (Object as { groupBy?: unknown }).groupBy;
    });

    for (let i = 0; i < 6; i++) {
        await page.goto(url);
        await page.waitForLoadState('load');
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    }

    expect(beacons).toBe(0);
    expect(lines()).toEqual([]);
});

test('an automated browser with navigator.webdriver sends no beacons', async ({ page }) => {
    const url = throwingPage();
    let beacons = 0;
    page.on('request', (request) => {
        if (request.url().includes('gds-monitoring-js-error')) beacons++;
    });

    for (let i = 0; i < 6; i++) {
        await page.goto(url);
        await page.waitForLoadState('load');
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
    }

    expect(beacons).toBe(0);
    expect(lines()).toEqual([]);
});
