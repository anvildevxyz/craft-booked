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

/** Set a date field to a day in July 2031, in the user's date format taken from a known date. */
async function setDay(page: Page, name: string, sample: string, sampleDay: number, day: number): Promise<void> {
  const value = sample.replace(new RegExp(`(^|\\D)0?${sampleDay}(?=\\D|$)`), (_m, lead) => `${lead}${String(day).padStart(2, '0')}`);
  await page.fill(`[name="${name}[date]"]`, value);
}

/** A new booking in the CP for a service of the fixture (#193). */
async function newBooking(page: Page, service: string, email: string, sample: string, start: number, end?: number): Promise<number> {
  await page.goto(`${ORIGIN}/admin/booked/bookings/new`);
  const value = await page.locator('#serviceId option', { hasText: service }).getAttribute('value');
  await page.selectOption('#serviceId', value ?? '');
  await expect(page.locator('#booked-end-date')).toBeVisible();
  await expect(page.locator('#booked-times')).toBeHidden();
  await page.fill('[name="userName"]', 'E2E Multi-day');
  await page.fill('[name="userEmail"]', `md177e2e-${email}@example.test`);
  await page.selectOption('[name="status"]', 'confirmed');
  await setDay(page, 'bookingDate', sample, 1, start);
  if (end) {
    await setDay(page, 'endDate', sample, 1, end);
  }
  return save(page);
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

  test('a new booking for a day service gets an end date (#193)', async ({ page }) => {
    await login(page);
    await page.goto(`${ORIGIN}/admin/booked/bookings/${ids.second}`);
    // The 4th is the start of the second booking; turn its date into a sample for the 1st.
    const fourth = await page.inputValue('[name="bookingDate[date]"]');
    const sample = fourth.replace(/(^|\D)0?4(?=\D|$)/, (_m, lead) => `${lead}01`);

    // A timed service keeps the time fields.
    await page.goto(`${ORIGIN}/admin/booked/bookings/new`);
    await expect(page.locator('#booked-times')).toBeVisible();
    await expect(page.locator('#booked-end-date')).toBeHidden();

    // Free days: saved as a range without times.
    expect(await newBooking(page, 'E2E Multi-day Stay', 'new-free', sample, 7, 8)).toBe(302);
    expect(fixture('range-of', 'new-free')).toBe('2031-07-07 2031-07-08 none');

    // Full days are refused, as for an edit.
    expect(await newBooking(page, 'E2E Multi-day Stay', 'new-full', sample, 1, 2)).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/days|Tage/i);
    await expect(page.locator('#booked-end-date')).toBeVisible();
    expect(fixture('range-of', 'new-full')).toBe('missing');

    // A fixed number of days fills in the end date.
    expect(await newBooking(page, 'E2E Multi-day Weekend', 'new-weekend', sample, 10)).toBe(302);
    expect(fixture('range-of', 'new-weekend')).toBe('2031-07-10 2031-07-11 none');

    // ...and refuses another number of days.
    expect(await newBooking(page, 'E2E Multi-day Weekend', 'new-weekend-long', sample, 14, 20)).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/\b2\b/);
    expect(fixture('range-of', 'new-weekend-long')).toBe('missing');

    // Free days take from minDays to maxDays (1 to 7 here).
    expect(await newBooking(page, 'E2E Multi-day Stay', 'new-too-long', sample, 14, 25)).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/\b7\b/);
    expect(fixture('range-of', 'new-too-long')).toBe('missing');

    // A missing end date comes back with the service and its end date field.
    expect(await newBooking(page, 'E2E Multi-day Stay', 'new-no-end', sample, 14)).toBe(200);
    await expect(page.locator('#booked-end-date')).toBeVisible();
    await expect(page.locator('#booked-times')).toBeHidden();
    await expect(page.locator('#serviceId option:checked')).toHaveText(/E2E Multi-day Stay/);
    expect(fixture('range-of', 'new-no-end')).toBe('missing');
  });
});
