const { test, expect } = require('@playwright/test');
const { signIn } = require('./support/session');

const adminEmail = process.env.NHL_TEST_ADMIN_EMAIL || 'test-admin@example.test';
const adminPassword = process.env.NHL_TEST_ADMIN_PASSWORD || 'TestOnlyAdmin!2026';
const officerEmail = process.env.NHL_TEST_OFFICER_EMAIL || 'test-officer@example.test';
const officerPassword = process.env.NHL_TEST_OFFICER_PASSWORD || 'TestOnlyOfficer!2026';

test('report and sidebar preferences persist per user across navigation and login', async ({ page, browser }) => {
    await page.setViewportSize({ width: 1366, height: 900 });
    await signIn(page, adminEmail, adminPassword);

    await page.goto('/reports/payments.php?search=preference-check&status=VOIDED&start_date=2026-02-01&end_date=2026-02-28&per_page=5&page=3');
    await expect(page.locator('input[name="search"]')).toHaveValue('preference-check');
    await expect(page.locator('select[name="status"]')).toHaveValue('VOIDED');
    await expect(page.locator('input[name="start_date"]')).toHaveValue('2026-02-01');
    await expect(page.locator('input[name="end_date"]')).toHaveValue('2026-02-28');
    await expect(page.locator('select[name="per_page"]')).toHaveValue('5');
    await expect(page.getByText('Report preferences saved to your account.')).toHaveCount(0);

    await page.goto('/reports/employees.php');
    await page.goto('/reports/payments.php');
    await expect(page.locator('input[name="search"]')).toHaveValue('preference-check');
    await expect(page.locator('select[name="status"]')).toHaveValue('VOIDED');
    await expect(page.locator('select[name="per_page"]')).toHaveValue('5');
    await expect(page.getByText('Report preferences saved to your account.')).toHaveCount(0);

    await page.goto('/actions/logout.php');
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/reports/payments.php');
    await expect(page.locator('input[name="search"]')).toHaveValue('preference-check');
    await expect(page.locator('input[name="start_date"]')).toHaveValue('2026-02-01');
    await expect(page.locator('select[name="per_page"]')).toHaveValue('5');

    await page.getByRole('link', { name: 'Clear', exact: true }).click();
    await expect(page.locator('input[name="search"]')).toHaveValue('');
    await expect(page.locator('select[name="status"]')).toHaveValue('POSTED');
    await page.reload();
    await expect(page.locator('input[name="search"]')).toHaveValue('');
    await expect(page.locator('select[name="per_page"]')).toHaveValue('25');

    const collapseToggle = page.locator('#sidebar-collapse-toggle');
    await expect(collapseToggle).toBeVisible();
    if (await page.locator('#app-wrapper').evaluate(el => el.classList.contains('sidebar-collapsed'))) {
        const expandedResponse = page.waitForResponse(response =>
            response.url().includes('/actions/preferences.php') && response.request().method() === 'POST'
        );
        await collapseToggle.click();
        await expandedResponse;
    }
    const savedResponse = page.waitForResponse(response =>
        response.url().includes('/actions/preferences.php') && response.request().method() === 'POST'
    );
    await collapseToggle.click();
    await savedResponse;
    await expect(page.locator('#app-wrapper')).toHaveClass(/sidebar-collapsed/);
    await expect(page.getByText('Sidebar preference saved to your account.')).toHaveCount(0);
    await page.goto('/reports/employees.php');
    await expect(page.locator('#app-wrapper')).toHaveClass(/sidebar-collapsed/);
    await page.goto('/actions/logout.php');
    await signIn(page, adminEmail, adminPassword);
    await expect(page.locator('#app-wrapper')).toHaveClass(/sidebar-collapsed/);

    await page.goto('/reports/payments.php');
    await page.context().setOffline(true);
    await expect(page.locator('#connection-status')).toBeVisible();
    const searchInput = page.locator('input[name="search"]');
    await searchInput.fill('offline-input-check');
    await page.locator('form').first().evaluate(form => form.requestSubmit());
    await expect(page.locator('#connection-status-message')).toContainText('This form was not submitted');
    await expect(searchInput).toHaveValue('offline-input-check');
    await page.context().setOffline(false);
    await expect(page.locator('#connection-status')).toContainText('Connection restored');

    const officerPage = await browser.newPage();
    await signIn(officerPage, officerEmail, officerPassword);
    await officerPage.goto('/reports/payments.php');
    await expect(officerPage.locator('input[name="search"]')).toHaveValue('');
    await expect(officerPage.locator('select[name="status"]')).toHaveValue('POSTED');
    await officerPage.close();

    await page.goto('/settings/preferences.php');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: /Reset My Preferences/ }).click();
    await expect(page.getByText(/Your saved preferences were reset/)).toBeVisible();
    await page.goto('/reports/payments.php');
    await expect(page.locator('input[name="search"]')).toHaveValue('');
    await expect(page.locator('select[name="status"]')).toHaveValue('POSTED');
});
