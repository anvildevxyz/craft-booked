import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

/**
 * A multi-day booking in the control panel (#177): the form shows an end date
 * and no times. A save without changes, a longer range, a refused range on
 * days that are full, and an end date before the start date.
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

const origin = (): string => new URL(process.env.BOOKED_E2E_URL ?? 'https://craft-plugin-dev.ddev.site').origin;

async function login(page: Page): Promise<void> {
  await page.goto(`${origin()}/admin/login`);
  await page.fill('input[name=username]', CP_USER);
  await page.fill('input[name=password]', CP_PASSWORD);
  await page.click('button.submit.btn');
  await page.waitForURL(/\/admin\/(dashboard|booked)/);
}

/**
 * Set the end date in July 2031. The field uses the user's date format, so take
 * the shown value (2 July 2031) and replace only its day part.
 */
async function setEndDay(page: Page, day: number): Promise<void> {
  await page.evaluate((target) => {
    const input = document.querySelector('[name="endDate[date]"]') as HTMLInputElement;
    input.value = input.value.replace(/(^|\D)0?2(?=\D|$)/, (_m, lead) => `${lead}${target}`);
  }, String(day));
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
    const edit = `${origin()}/admin/booked/bookings/${ids.first}`;

    // A save without changes works (was: 400 missing body param "startTime").
    await page.goto(edit);
    await expect(page.locator('[name="endDate[date]"]')).toBeVisible();
    await expect(page.locator('[name="startTime[time]"]')).toHaveCount(0);
    expect(await save(page)).toBeLessThan(400);
    await expect(page).toHaveURL(/\/admin\/booked\/bookings(\?|$)/);
    expect(fixture('range', String(ids.first))).toBe('2031-07-01 2031-07-02');

    // A longer range on free days is saved.
    await page.goto(edit);
    await setEndDay(page, 3);
    expect(await save(page)).toBeLessThan(400);
    await expect(page).toHaveURL(/\/admin\/booked\/bookings(\?|$)/);
    expect(fixture('range', String(ids.first))).toBe('2031-07-01 2031-07-03');

    // A range onto the full days of the second booking is refused with a message.
    await page.goto(edit);
    await page.evaluate(() => {
      const input = document.querySelector('[name="endDate[date]"]') as HTMLInputElement;
      input.value = input.value.replace(/(^|\D)0?3(?=\D|$)/, (_m, lead) => `${lead}4`);
    });
    expect(await save(page)).toBe(200);
    await expect(page).not.toHaveTitle(/Error/);
    await expect(page.locator('#notifications')).toContainText(/days|Tage/i);
    expect(fixture('range', String(ids.first))).toBe('2031-07-01 2031-07-03');

    // An end date before the start date is refused.
    await page.goto(`${origin()}/admin/booked/bookings/${ids.second}`);
    await page.evaluate(() => {
      const input = document.querySelector('[name="endDate[date]"]') as HTMLInputElement;
      input.value = input.value.replace(/(^|\D)0?5(?=\D|$)/, (_m, lead) => `${lead}3`);
    });
    expect(await save(page)).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/before|vor/i);
    expect(fixture('range', String(ids.second))).toBe('2031-07-04 2031-07-05');
  });
});
