import { expect, test } from '@playwright/test';
import { lines, setup } from './wp';

/**
 * A script an add-on echoes on a form's submission, before the theme adds the
 * policy's nonce: the browser blocks it, and one visitor's submission is
 * enough to log it. The page's own scripts, which got the nonce, are not.
 */
test.describe.configure({ mode: 'serial' });

test.afterAll(() => {
    setup();
});

for (const method of ['postback', 'iframe']) {
    test(`an add-on's script without the nonce is logged on ${method}`, async ({ page }) => {
        const site = setup('csp', method);
        const blocked: string[] = [];
        page.on('console', (message) => {
            if (message.type() === 'error' && /Content Security Policy/.test(message.text())) blocked.push(message.text());
        });

        await page.goto(site.page);
        expect(blocked).toEqual([]);
        await page.locator(`#input_${site.form}_1`).fill('Jane Secret');
        await page.locator('input[type="submit"], button[type="submit"]').first().click();
        await expect(page.locator('.gform_confirmation_message')).toBeVisible();

        expect(blocked).toHaveLength(1);
        await expect.poll(() => lines().filter((line) => line.includes('report csp'))).toEqual([
            expect.stringMatching(new RegExp(`^gds-monitoring: report csp blog 1: own script blocked on POST /\\S* form ${site.form}, before the doctype: GDS_E2E\\.track\\(\\)$`)),
        ]);
    });
}
