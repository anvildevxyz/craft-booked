import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

/**
 * A blackout date scoped to a location and an employee that are disabled
 * (#173). Opening it in the control panel and saving without a change must
 * keep its scope. Before, the form lost both, and the blackout became global.
 * A trashed location, which the form cannot show, must stay. A select that the
 * user cleared must still clear.
 *
 *   BOOKED_CP_USER=… BOOKED_CP_PASSWORD=… \
 *   npx playwright test -c tests/e2e/playwright.config.ts blackout-cp
 *
 * The CP login comes from the environment, so no credentials live in the repo.
 */

const CP_USER = process.env.BOOKED_CP_USER ?? '';
const CP_PASSWORD = process.env.BOOKED_CP_PASSWORD ?? '';
/** The Craft project root, relative to the plugin root that Playwright runs from. */
const PROJECT_ROOT = process.env.BOOKED_E2E_PROJECT_ROOT ?? '../..';
const FIXTURE = 'plugins/craft-booked/tests/integration-live/blackout-fixture.php';
const ORIGIN = new URL(process.env.BOOKED_E2E_URL ?? 'https://craft-plugin-dev.ddev.site').origin;

const fixture = (...args: string[]): string =>
  execFileSync('ddev', ['exec', 'php', FIXTURE, ...args], { cwd: PROJECT_ROOT, encoding: 'utf8' }).trim();

async function login(page: Page): Promise<void> {
  await page.goto(`${ORIGIN}/admin/login`);
  await page.fill('input[name=username]', CP_USER);
  await page.fill('input[name=password]', CP_PASSWORD);
  await page.click('button.submit.btn');
  await page.waitForURL(/\/admin\/(dashboard|booked)/);
}

test.describe('Blackout date in the CP', () => {
  test.skip(!CP_USER || !CP_PASSWORD, 'Set BOOKED_CP_USER and BOOKED_CP_PASSWORD');

  let ids: { blackout: number; location: number; employee: number };
  test.beforeAll(() => {
    ids = JSON.parse(fixture('setup'));
  });
  test.afterAll(() => fixture('purge'));

  test('a save without changes keeps a disabled location and employee', async ({ page }) => {
    await login(page);
    await page.goto(`${ORIGIN}/admin/booked/blackout-dates/${ids.blackout}`);

    // The form shows both, so it posts them back.
    await expect(page.locator(`[name="locationIds[]"][value="${ids.location}"]`)).toHaveCount(1);
    await expect(page.locator(`[name="employeeIds[]"][value="${ids.employee}"]`)).toHaveCount(1);

    await Promise.all([
      page.waitForURL(/\/admin\/booked\/blackout-dates(\?|$)/),
      page.click('button[type=submit]'),
    ]);

    expect(JSON.parse(fixture('scope', String(ids.blackout)))).toEqual({
      locations: [ids.location],
      employees: [ids.employee],
    });

    // A trashed location no longer loads, so the form cannot show it. A save keeps it.
    fixture('trash-location', String(ids.location));
    await page.goto(`${ORIGIN}/admin/booked/blackout-dates/${ids.blackout}`);
    await expect(page.locator(`[name="locationIds[]"][value="${ids.location}"]`)).toHaveCount(0);
    await Promise.all([page.waitForURL(/\/admin\/booked\/blackout-dates(\?|$)/), page.click('button[type=submit]')]);
    expect(JSON.parse(fixture('scope', String(ids.blackout)))).toEqual({ locations: [ids.location], employees: [ids.employee] });

    // An employee select that the user cleared still clears the employees.
    await page.goto(`${ORIGIN}/admin/booked/blackout-dates/${ids.blackout}`);
    await expect(page.locator('[name="employeeIds"]')).toHaveValue('');
    await page.locator('#employeeIds-field [name="employeeIds[]"]').evaluateAll((inputs) => inputs.forEach((i) => i.remove()));
    await Promise.all([page.waitForURL(/\/admin\/booked\/blackout-dates(\?|$)/), page.click('button[type=submit]')]);
    expect(JSON.parse(fixture('scope', String(ids.blackout)))).toEqual({ locations: [ids.location], employees: [] });
  });
});
