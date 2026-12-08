import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

/**
 * A multi-day booking in the control panel (#177): the form shows an end date
 * and no times. A save without changes, a longer range, a refused range on
 * days that are full, an end date before the start date, and a cancelled
 * booking that cannot come back on days that are full now.
 *
 *   BOOKED_CP_USER=… BOOKED_CP_PASSWORD=… \
 *   npx playwright test -c tests/e2e/playwright.config.ts multiday-cp
 *
 * The CP login comes from the environment, so no credentials live in the repo.
 */

const CP_USER = process.env.BOOKED_CP_USER ?? '';
const CP_PASSWORD = process.env.BOOKED_CP_PASSWORD ?? '';
/** The Craft project root, relative to the plugin root that Playwright runs from. */
const PROJECT_ROOT = process.env.BOOKED_E2E_PROJECT_ROOT ?? '../..';
const FIXTURE = 'plugins/craft-booked/tests/integration-live/multiday-fixture.php';

const fixture = (...args: string[]): string =>
  execFileSync('ddev', ['exec', 'php', FIXTURE, ...args], { cwd: PROJECT_ROOT, encoding: 'utf8' }).trim();

const ORIGIN = new URL(process.env.BOOKED_E2E_URL ?? 'https://craft-plugin-dev.ddev.site').origin;

async function login(page: Page): Promise<void> {
  await page.goto(`${ORIGIN}/admin/login`);
  await page.fill('input[name=username]', CP_USER);
  await page.fill('input[name=password]', CP_PASSWORD);
  await page.click('button.submit.btn');
  await page.waitForURL(/\/admin\/(dashboard|booked)/);
}

/**
 * Change the day of the end date in July 2031. The field uses the user's date
 * format, so replace only the day part of the shown value.
 */
async function setEndDay(page: Page, from: number, to: number): Promise<void> {
  await page.evaluate(([oldDay, newDay]) => {
    const input = document.querySelector('[name="endDate[date]"]') as HTMLInputElement;
    input.value = input.value.replace(new RegExp(`(^|\\D)0?${oldDay}(?=\\D|$)`), (_m, lead) => `${lead}${newDay}`);
  }, [from, to]);
}

async function save(page: Page): Promise<number> {
  const [response] = await Promise.all([
    page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/')),
    page.locator('#action-buttons [type=submit], button.btn.submit[type=submit]').first().click(),
  ]);
  await page.waitForLoadState('domcontentloaded');
  return response.status();
}

test.describe('Multi-day booking in the CP', () => {
  test.skip(!CP_USER || !CP_PASSWORD, 'Set BOOKED_CP_USER and BOOKED_CP_PASSWORD');

  let ids: { first: number; second: number };
  test.beforeAll(() => {
    ids = JSON.parse(fixture('setup'));
  });
  test.afterAll(() => fixture('purge'));

  test('save, longer range, refused range, wrong order', async ({ page }) => {
    await login(page);
    const edit = `${ORIGIN}/admin/booked/bookings/${ids.first}`;

    // A save without changes works (was: 400 missing body param "startTime").
    await page.goto(edit);
    await expect(page.locator('[name="endDate[date]"]')).toBeVisible();
    await expect(page.locator('[name="startTime[time]"]')).toHaveCount(0);
    expect(await save(page)).toBeLessThan(400);
    await expect(page).toHaveURL(/\/admin\/booked\/bookings(\?|$)/);
    expect(fixture('range', String(ids.first))).toBe('2031-07-01 2031-07-02');

    // A longer range on free days is saved.
    await page.goto(edit);
    await setEndDay(page, 2, 3);
    expect(await save(page)).toBeLessThan(400);
    await expect(page).toHaveURL(/\/admin\/booked\/bookings(\?|$)/);
    expect(fixture('range', String(ids.first))).toBe('2031-07-01 2031-07-03');

    // A range onto the full days of the second booking is refused with a message.
    await page.goto(edit);
    await setEndDay(page, 3, 4);
    expect(await save(page)).toBe(200);
    await expect(page).not.toHaveTitle(/Error/);
    await expect(page.locator('#notifications')).toContainText(/days|Tage/i);
    expect(fixture('range', String(ids.first))).toBe('2031-07-01 2031-07-03');

    // An end date before the start date is refused.
    await page.goto(`${ORIGIN}/admin/booked/bookings/${ids.second}`);
    await setEndDay(page, 5, 3);
    expect(await save(page)).toBe(200);
    await expect(page.locator('#endDate-field, [id$="endDate-field"]').first()).toContainText(/before|vor/i);
    expect(fixture('range', String(ids.second))).toBe('2031-07-04 2031-07-05');

    // A cancelled booking cannot come back on days that someone else took since.
    fixture('cancel', String(ids.first));
    fixture('book', '2031-07-02', '2031-07-02');
    await page.goto(edit);
    await page.selectOption('[name="status"]', 'confirmed');
    expect(await save(page)).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/days|Tage/i);
    expect(fixture('status', String(ids.first))).toBe('cancelled');
  });
});
