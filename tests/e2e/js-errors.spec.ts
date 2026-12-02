import { expect, test, type Page } from '@playwright/test';
import { lines, setup } from './wp';

/**
 * Visitors' browsers sending the errors the site's own scripts throw and the
 * files they fail to load: each seen on 5 page views is reported once; an
 * inline script's error is not, nor a file that is on the server.
 */
test.describe.configure({ mode: 'serial' });

function throwingPage(): string {
    const url = new URL(setup().page);
    url.searchParams.set('gds_e2e_throw', '1');
    return url.toString();
}

/** Six page views, each waiting until its browser has sent its errors. */
async function visit(page: Page, url: string, beacons: number): Promise<void> {
    for (let i = 0; i < 6; i++) {
        let sent = 0;
        const all = new Promise<void>((resolve) => {
            page.on('request', function listener(request) {
                if (decodeURIComponent(request.url()).includes('/gds/monitoring/js-error') && ++sent === beacons) {
                    page.off('request', listener);
                    resolve();
                }
            });
        });
        await page.goto(url);
        await all;
    }
}

test('an error a site script throws and a missing script are reported once', async ({ page }) => {
    await visit(page, throwingPage(), 2);

    await expect.poll(() => lines().sort()).toEqual([
        expect.stringMatching(/^gds-monitoring: report js blog 1: TypeError: .+ at plugins\/gds-monitoring\/tests\/e2e\/throws\.js:3$/),
        'gds-monitoring: report js blog 1: missing file at plugins/gds-monitoring/tests/e2e/gone.js',
    ]);
});

test('a script on the server that failed to load is not reported', async ({ page }) => {
    const url = throwingPage();
    await page.route('**/tests/e2e/throws.js', (route) => route.abort());

    await visit(page, url, 2);

    await expect.poll(lines).toEqual([
        'gds-monitoring: report js blog 1: missing file at plugins/gds-monitoring/tests/e2e/gone.js',
    ]);
});
