const { expect } = require('@playwright/test');

async function signIn(page, email, password) {
    await page.goto('/');
    await page.getByLabel('HR Email').fill(email);
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: /Sign in to HR Console/ }).click();
    await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible();
    await expect(page.locator('a[href*="tok="]')).toHaveCount(0);
    await expect(page.locator('form input[name="tok"]')).toHaveCount(0);
}

module.exports = { signIn };
