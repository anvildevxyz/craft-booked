import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

/**
 * Resources in the control panel (#160): create, edit, a refused delete while a
 * future booking holds the resource, and a delete once it is free. Also a
 * booking that an admin moves onto a room that is taken: the CP refuses it
 * with a message and keeps the booking (#147).
 *
 *   BOOKED_E2E_URL="https://craft-plugin-dev.ddev.site/wizard/service" \
 *   BOOKED_CP_USER=… BOOKED_CP_PASSWORD=… \
 *   npx playwright test -c tests/e2e/playwright.config.ts resources-cp
 *
 * The CP login comes from the environment, so no credentials live in the repo.
 */

const CP_USER = process.env.BOOKED_CP_USER ?? '';
const CP_PASSWORD = process.env.BOOKED_CP_PASSWORD ?? '';
/** The Craft project root, relative to the plugin root that Playwright runs from. */
const PROJECT_ROOT = process.env.BOOKED_E2E_PROJECT_ROOT ?? '../..';
const FIXTURE = 'plugins/craft-booked/tests/integration-live/resource-fixture.php';
const TITLE = `E2E Resource ${Date.now()}`;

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

/** Select the row of our resource in the element index and choose "Delete". */
async function startDelete(page: Page): Promise<void> {
  await page.goto(`${origin()}/admin/booked/resources`);
  const row = page.locator('tr', { hasText: TITLE });
  await row.locator('.checkbox').first().click();
  await page.getByRole('combobox', { name: 'Actions' }).click();
  await page.getByRole('button', { name: /^Delete/ }).or(page.getByRole('option', { name: /^Delete/ })).first().click();
}

test.describe('Resources in the CP', () => {
  test.skip(!CP_USER || !CP_PASSWORD, 'Set BOOKED_CP_USER and BOOKED_CP_PASSWORD');

  test.beforeAll(() => fixture('purge'));
  test.afterAll(() => fixture('purge'));

  test('create, edit, refused delete, delete', async ({ page }) => {
    // Craft confirms a plain delete with a native dialog.
    page.on('dialog', (dialog) => dialog.accept());
    await login(page);

    // Create.
    await page.goto(`${origin()}/admin/booked/resources/new`);
    await page.fill('#title', TITLE);
    await page.fill('#quantity', '3');
    await page.click('button[type=submit]');
    await page.waitForURL(/\/admin\/booked\/resources(\?.*)?$/);
    const row = page.locator('tr', { hasText: TITLE });
    await expect(row).toBeVisible();
    await expect(row).toContainText('3');

    // A quantity of 0 is refused with a field error.
    await row.locator('a', { hasText: TITLE }).click();
    await page.waitForURL(/\/admin\/booked\/resources\/\d+/);
    const id = page.url().match(/resources\/(\d+)/)![1];
    await page.fill('#quantity', '0');
    await page.click('button[type=submit]');
    await expect(page.locator('#quantity-field .errors, #quantity-errors, .field .errors').first()).toBeVisible();

    // Edit.
    await page.fill('#quantity', '5');
    await page.click('button[type=submit]');
    await page.waitForURL(/\/admin\/booked\/resources(\?.*)?$/);
    await expect(page.locator('tr', { hasText: TITLE })).toContainText('5');

    // Refused delete: the delete dialog shows the bookings blocker.
    fixture('hold', id);
    await startDelete(page);
    const modal = page.locator('.modal:visible, [role=dialog]:visible').last();
    await expect(modal).toContainText('future booking');
    await page.keyboard.press('Escape');
    await page.reload();
    await expect(page.locator('tr', { hasText: TITLE })).toBeVisible();

    // Delete once it is free.
    fixture('release');
    await startDelete(page);
    await expect(page.locator('tr', { hasText: TITLE })).toHaveCount(0);
  });

  test('moving a booking onto a taken room is refused with a message', async ({ page }) => {
    const rental = JSON.parse(fixture('rental')) as { rental: number; workshop: number; date: string };
    const pair = JSON.parse(fixture('pair', String(rental.rental), String(rental.workshop), rental.date)) as { rental: number; workshop: number };
    await login(page);

    await page.goto(`${origin()}/admin/booked/bookings/${pair.rental}`);
    await page.evaluate(() => {
      const set = (name: string, value: string) => {
        (document.querySelector(`[name="${name}"]`) as HTMLInputElement).value = value;
      };
      set('startTime[time]', '10:00');
      set('endTime[time]', '11:00');
    });
    const [response] = await Promise.all([
      page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/admin/')),
      page.locator('#action-buttons [type=submit], button.btn.submit[type=submit]').first().click(),
    ]);

    // The form comes back with the refusal, not with a Twig error page.
    expect(response.status()).toBe(200);
    await expect(page).not.toHaveTitle(/Error/);
    await expect(page.locator('#notifications')).toContainText(/booked|available|room/i);
    expect(fixture('time', String(pair.rental))).toBe('09:00:00');
  });
});
