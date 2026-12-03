import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

/**
 * A customer rents a room with no staff through the wizard (#161). The time is
 * then gone for another service that uses the same room. The service form in
 * the control panel keeps the required resources when it is saved.
 *
 *   BOOKED_E2E_URL="https://craft-plugin-dev.ddev.site/wizard/service" \
 *   BOOKED_CP_USER=… BOOKED_CP_PASSWORD=… \
 *   npx playwright test -c tests/e2e/playwright.config.ts resource-rental
 */

const PROJECT_ROOT = process.env.BOOKED_E2E_PROJECT_ROOT ?? '../..';
const FIXTURE = 'plugins/craft-booked/tests/integration-live/resource-fixture.php';
const CP_USER = process.env.BOOKED_CP_USER ?? '';
const CP_PASSWORD = process.env.BOOKED_CP_PASSWORD ?? '';

const fixture = (...args: string[]): string =>
  execFileSync('ddev', ['exec', 'php', FIXTURE, ...args], { cwd: PROJECT_ROOT, encoding: 'utf8' }).trim();

let ids: { rental: number; workshop: number; room: number; date: string };

async function openDay(page: Page, serviceId: number): Promise<void> {
  await page.goto(`?serviceId=${serviceId}`);
  const day = page.locator(`[data-booked-date="${ids.date}"]`);
  await expect(page.locator('[data-booked-date]').first()).toBeVisible();
  for (let i = 0; i < 3 && (await day.count()) === 0; i++) {
    await Promise.all([
      page.waitForResponse((r) => r.url().includes('availability/calendar')),
      page.locator('[data-booked-cal="next"]').click(),
    ]);
  }
  await expect(day).not.toHaveAttribute('aria-disabled', 'true');
  await Promise.all([page.waitForResponse((r) => r.url().includes('availability/slots')), day.click()]);
}

const step = (page: Page, id: string) => page.locator(`[data-booked-step="${id}"]`);
const slots = (page: Page) => page.locator('[data-booked-time]');

test.beforeAll(() => {
  fixture('purge');
  ids = JSON.parse(fixture('rental'));
});
test.afterAll(() => fixture('purge'));

test('rent a room; the time is gone for the other service', async ({ page }) => {
  await openDay(page, ids.rental);
  await expect(slots(page)).toHaveCount(3);

  // Wait for the hold: a robot can submit before the wizard has its token.
  await Promise.all([
    page.waitForResponse((r) => r.url().includes('locks/slot')),
    page.locator('[data-booked-time="10:00"]').click(),
  ]);
  await step(page, 'datetime').locator('[data-booked-action="next"]').click();
  await step(page, 'info').locator('[data-booked-field="name"]').fill('Ada Lovelace');
  await step(page, 'info').locator('[data-booked-field="email"]').fill(`res160e2e-${Date.now()}@example.test`);
  await step(page, 'info').locator('[data-booked-action="next"]').click();
  await step(page, 'review').locator('[data-booked-action="submit"]').click();
  await expect(page.locator('[data-booked-summary="booking-id"]')).not.toBeEmpty();

  await openDay(page, ids.workshop);
  await expect(slots(page)).toHaveCount(2);
  await expect(page.locator('[data-booked-time="10:00"]')).toHaveCount(0);
});

test('the service form keeps and changes its required resources', async ({ page }) => {
  test.skip(!CP_USER || !CP_PASSWORD, 'Set BOOKED_CP_USER and BOOKED_CP_PASSWORD');
  const origin = new URL(process.env.BOOKED_E2E_URL!).origin;
  await page.goto(`${origin}/admin/login`);
  await page.fill('input[name=username]', CP_USER);
  await page.fill('input[name=password]', CP_PASSWORD);
  await page.click('button.submit.btn');
  await page.waitForURL(/\/admin\/(dashboard|booked)/);

  await page.goto(`${origin}/admin/booked/services/${ids.workshop}`);
  const row = page.locator('#resourceRequirements tbody tr');
  await expect(row).toHaveCount(1);
  await expect(row.locator('select')).toHaveValue(String(ids.room));
  await row.locator('td.number-cell').click();
  await row.locator('[name$="[quantity]"]').fill('2');
  await row.getByRole('switch').click();
  await page.locator('#main-form button[type=submit], #header .btn.submit').first().click();
  await page.waitForURL(/\/admin\/booked\/services(\?.*)?$/);

  expect(JSON.parse(fixture('requirements', String(ids.workshop)))).toEqual([
    { resourceId: ids.room, quantity: 2, perSeat: true },
  ]);
});
