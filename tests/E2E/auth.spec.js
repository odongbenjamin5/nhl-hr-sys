const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { test, expect } = require('@playwright/test');
const { signIn } = require('./support/session');

const adminEmail = process.env.NHL_TEST_ADMIN_EMAIL || 'test-admin@example.test';
const adminPassword = process.env.NHL_TEST_ADMIN_PASSWORD || 'TestOnlyAdmin!2026';
const officerEmail = process.env.NHL_TEST_OFFICER_EMAIL || 'test-officer@example.test';
const officerPassword = process.env.NHL_TEST_OFFICER_PASSWORD || 'TestOnlyOfficer!2026';

test('unauthenticated users are redirected from protected pages', async ({ page }) => {
    for (const protectedPath of [
        '/settings/users.php',
        '/employment/contract-templates.php',
        '/employment/contract-generate.php',
        '/employment/contracts.php',
    ]) {
        await page.goto(protectedPath);
        await expect(page.getByLabel('HR Email')).toBeVisible();
        expect(new URL(page.url()).searchParams.get('next')).toBe(protectedPath);
    }
});

test('invalid credentials do not authenticate', async ({ page }) => {
    await page.goto('/');
    await page.getByLabel('HR Email').fill(adminEmail);
    await page.getByLabel('Password').fill('incorrect-test-password');
    await page.getByRole('button', { name: /Sign in to HR Console/ }).click();
    await expect(page.getByText('Invalid email or password. Only HR accounts can log in.')).toBeVisible();
});

test('HR administrator can access account management and server validation rejects invalid email', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/settings/users.php');
    await expect(page.getByRole('heading', { name: 'HR User Accounts' })).toBeVisible();

    const csrfToken = await page.locator('form input[name="csrf_token"]').first().inputValue();
    const response = await page.request.post('/settings/users.php', {
        form: {
            csrf_token: csrfToken,
            name: 'Invalid Test User',
            email: 'not-an-email',
            password: 'NotUsed!2026',
            role: 'HR_OFFICER',
        },
    });

    expect(response.status()).toBe(200);
    expect(await response.text()).toContain('Invalid email.');
});

test('HR officer is denied administrator-only account management', async ({ page }) => {
    await signIn(page, officerEmail, officerPassword);
    const response = await page.goto('/settings/users.php');

    expect(response.status()).toBe(403);
    await expect(page.getByText('Access denied. HR Administrator role required.')).toBeVisible();

    for (const action of ['/actions/payroll/approve.php', '/actions/payroll/pay.php']) {
        const actionResponse = await page.goto(action);
        expect(actionResponse.status()).toBe(403);
    }
});

test('private employee files require login and reject traversal paths', async ({ page }) => {
    await page.goto('/files.php?path=photos%2Fmissing.jpg');
    await expect(page.getByLabel('HR Email')).toBeVisible();
    expect(new URL(page.url()).searchParams.get('next')).toBe('/files.php?path=photos%2Fmissing.jpg');

    await signIn(page, adminEmail, adminPassword);
    const filename = `${crypto.randomBytes(16).toString('hex')}.png`;
    const photoDirectory = path.join(__dirname, '..', '..', 'storage', 'uploads', 'photos');
    const photoPath = path.join(photoDirectory, filename);
    fs.mkdirSync(photoDirectory, { recursive: true });
    fs.writeFileSync(
        photoPath,
        Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p1sAAAAASUVORK5CYII=', 'base64')
    );

    try {
        const fileResponse = await page.request.get(`/files.php?path=${encodeURIComponent(`photos/${filename}`)}`);
        expect(fileResponse.status()).toBe(200);
        expect(fileResponse.headers()['content-type']).toContain('image/png');
        expect(fileResponse.headers()['content-disposition']).toContain('inline');
    } finally {
        fs.unlinkSync(photoPath);
    }

    const response = await page.goto('/files.php?path=..%2F..%2Fconfig%2Fconfig.php');
    expect(response.status()).toBe(404);
    await expect(page.locator('body')).not.toContainText('NHL_DB_PASS');
});

test('account creation without a CSRF token is ignored', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const response = await page.request.post('/settings/users.php', {
        form: {
            name: 'CSRF Test User',
            email: 'csrf-test@example.test',
            password: 'NotUsed!2026',
            role: 'HR_OFFICER',
        },
    });

    expect(response.status()).toBe(200);
    expect(await response.text()).not.toContain('csrf-test@example.test');
});
