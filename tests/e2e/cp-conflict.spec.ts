import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

/**
 * The CP conflict check for timed bookings (#194). Pending and no-show
 * bookings hold their time, so the CP must check them as it checks confirmed
 * ones, and count them as taken seats. A cancelled booking that comes back is
 * checked again. A save without changes needs no check.
 *
 *   BOOKED_CP_USER=… BOOKED_CP_PASSWORD=… \
 *   npx playwright test -c tests/e2e/playwright.config.ts cp-conflict
 */

const CP_USER = process.env.BOOKED_CP_USER ?? '';
const CP_PASSWORD = process.env.BOOKED_CP_PASSWORD ?? '';
const PROJECT_ROOT = process.env.BOOKED_E2E_PROJECT_ROOT ?? '../..';
const FIXTURE = 'plugins/craft-booked/tests/integration-live/conflict-fixture.php';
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

/** Opens a booking, sets its status and optionally its time, and saves. Returns the HTTP status. */
async function saveBooking(page: Page, id: number, status: string, time?: [string, string]): Promise<number> {
  await page.goto(`${ORIGIN}/admin/booked/bookings/${id}`);
  await page.selectOption('[name="status"]', status);
  if (time) {
    await page.evaluate(([start, end]) => {
      (document.querySelector('[name="startTime[time]"]') as HTMLInputElement).value = start;
      (document.querySelector('[name="endTime[time]"]') as HTMLInputElement).value = end;
    }, time);
  }
  const [response] = await Promise.all([
    page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/')),
    page.click('button[type=submit]'),
  ]);
  return response.status();
}

test.describe('CP conflict check', () => {
  test.skip(!CP_USER || !CP_PASSWORD, 'Set BOOKED_CP_USER and BOOKED_CP_PASSWORD');

  let ids: { first: number; second: number };
  test.beforeAll(() => {
    ids = JSON.parse(fixture('setup'));
  });
  test.afterAll(() => fixture('purge'));

  test('pending holds its time, and a cancelled booking is checked again', async ({ page }) => {
    await login(page);

    // A save without changes, as pending, needs no check.
    expect(await saveBooking(page, ids.second, 'pending')).toBe(302);
    expect(fixture('row', String(ids.second))).toBe('11:00 pending');

    // A pending booking cannot move onto a full slot.
    expect(await saveBooking(page, ids.second, 'pending', ['09:00', '10:00'])).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/09:00/);
    expect(fixture('row', String(ids.second))).toBe('11:00 pending');

    // A pending booking takes the seat: a confirmed one cannot move onto it.
    const third = Number(fixture('book', '14:00'));
    expect(await saveBooking(page, third, 'confirmed', ['11:00', '12:00'])).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/11:00/);
    expect(fixture('row', String(third))).toBe('14:00 confirmed');

    // A no-show holds its time too, and cannot move onto a full slot.
    expect(await saveBooking(page, third, 'no_show', ['09:00', '10:00'])).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/09:00/);
    expect(fixture('row', String(third))).toBe('14:00 confirmed');
    expect(await saveBooking(page, third, 'no_show')).toBe(302);
    // ...and it takes its seat: a confirmed booking cannot move onto it.
    const fourth = Number(fixture('book', '16:00'));
    expect(await saveBooking(page, fourth, 'confirmed', ['14:00', '15:00'])).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/14:00/);
    expect(fixture('row', String(fourth))).toBe('16:00 confirmed');

    // A cancelled booking cannot come back on a time that someone else took since.
    fixture('cancel', String(ids.first));
    fixture('book', '09:00');
    expect(await saveBooking(page, ids.first, 'confirmed')).toBe(200);
    await expect(page.locator('#notifications')).toContainText(/09:00/);
    expect(fixture('row', String(ids.first))).toBe('09:00 cancelled');
  });
});
