const { test, expect } = require('@playwright/test');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const { signIn } = require('./support/session');

const adminEmail = process.env.NHL_TEST_ADMIN_EMAIL || 'test-admin@example.test';
const adminPassword = process.env.NHL_TEST_ADMIN_PASSWORD || 'TestOnlyAdmin!2026';

test('administrator registers an employee through the browser workflow', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/employees/create.php');

    await page.locator('input[name="first_name"]').fill('Automation');
    await page.locator('input[name="last_name"]').fill('TestEmployee');
    await page.locator('select[name="gender"]').selectOption('OTHER');
    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('select[name="position_id"]').selectOption({ label: 'Test Analyst' });
    await page.locator('input[name="basic_salary"]').fill('1000000');
    await page.getByRole('button', { name: /Save Employee/ }).click();

    await expect(page.getByRole('heading', { name: 'Automation TestEmployee', exact: true })).toBeVisible();
    await expect(page.getByRole('alert')).toContainText('registered successfully.');

    await page.getByRole('tab', { name: 'Compensation' }).click();
    await expect(page.getByText('Salary History')).toBeVisible();
});

test('sidebar preserves scroll position, active module and refresh state', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/index.php');

    const sidebar = page.locator('#sidebar');
    const employeesToggle = page.locator('#nav-toggle-employees');
    if (await employeesToggle.getAttribute('aria-expanded') === 'false') {
        await employeesToggle.click();
    }
    await sidebar.evaluate((element) => {
        element.scrollTop = 100;
    });

    const scrollBeforeNavigation = await sidebar.evaluate((element) => element.scrollTop);
    expect(scrollBeforeNavigation).toBeGreaterThan(0);

    await page.locator('#sidebar a').filter({ hasText: 'All Employees' }).click();
    await expect(page).toHaveURL(/\/employees\/index\.php/);
    await expect.poll(() => sidebar.evaluate((element) => element.scrollTop)).toBe(scrollBeforeNavigation);
    await expect(page.locator('#sidebar a.active')).toContainText('All Employees');

    const settingsToggle = page.locator('#nav-toggle-settings');
    if (await settingsToggle.getAttribute('aria-expanded') === 'false') {
        await settingsToggle.click();
    }
    const companyLink = page.locator('#sidebar a').filter({ hasText: 'Company Details' });
    await companyLink.scrollIntoViewIfNeeded();
    const stableScroll = await sidebar.evaluate((element) => element.scrollTop);
    await companyLink.click();
    await expect(page).toHaveURL(/\/settings\/company\.php/);
    await expect.poll(() => sidebar.evaluate((element) => element.scrollTop)).toBe(stableScroll);
    await expect(page.locator('#sidebar a.active')).toContainText('Company Details');

    await page.reload();
    await expect.poll(() => sidebar.evaluate((element) => element.scrollTop)).toBe(stableScroll);
    await expect(page.locator('#sidebar a.active')).toContainText('Company Details');
});

test('desktop sidebar collapses to an icon rail and preserves its preference', async ({ page }) => {
    const pageErrors = [];
    const consoleErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
    });

    await signIn(page, adminEmail, adminPassword);
    await page.goto('/settings/preferences.php');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: /Reset My Preferences/ }).click();
    await expect(page.getByText(/Your saved preferences were reset/)).toBeVisible();

    const sidebar = page.locator('#sidebar');
    const wrapper = page.locator('#app-wrapper');
    const toggle = page.locator('#sidebar-collapse-toggle');
    const main = page.locator('.main');

    for (const width of [1024, 1280, 1366, 1440, 1920]) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(() => localStorage.setItem('nhlHrSidebarCollapsed', 'false'));
        await page.goto('/index.php');

        await expect(toggle).toBeVisible();
        await expect(wrapper).not.toHaveClass(/sidebar-collapsed/);
        await expect.poll(() => sidebar.evaluate((element) => getComputedStyle(element).width)).toBe('256px');
        await expect.poll(() => main.evaluate((element) => getComputedStyle(element).marginLeft)).toBe('256px');

        await toggle.click();
        await expect(wrapper).toHaveClass(/sidebar-collapsed/);
        await expect.poll(() => sidebar.evaluate((element) => getComputedStyle(element).width)).toBe('72px');
        await expect.poll(() => main.evaluate((element) => getComputedStyle(element).marginLeft)).toBe('72px');
        await expect(sidebar.locator('.nav-link .nav-label').first()).not.toBeVisible();
        await expect(sidebar.locator('.nav-link i').first()).toBeVisible();
        await expect(sidebar.locator('.nav-link').first()).toHaveAttribute('title', 'Dashboard');

        const documentWidth = await page.evaluate(() => ({
            viewport: document.documentElement.clientWidth,
            document: document.documentElement.scrollWidth,
        }));
        expect(documentWidth.document, `document overflow at ${width}px`).toBeLessThanOrEqual(documentWidth.viewport);

        await page.reload();
        await expect(wrapper).toHaveClass(/sidebar-collapsed/);
        await expect.poll(() => sidebar.evaluate((element) => getComputedStyle(element).width)).toBe('72px');
        await expect.poll(() => main.evaluate((element) => getComputedStyle(element).marginLeft)).toBe('72px');

        await toggle.click();
        await expect(wrapper).not.toHaveClass(/sidebar-collapsed/);
        await expect.poll(() => sidebar.evaluate((element) => getComputedStyle(element).width)).toBe('256px');
        await expect.poll(() => main.evaluate((element) => getComputedStyle(element).marginLeft)).toBe('256px');
        await expect(sidebar.locator('.nav-link .nav-label').first()).toBeVisible();
    }

    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/index.php');
    const collapsedPreferenceSaved = page.waitForResponse(response =>
        response.url().includes('/actions/preferences.php') && response.request().method() === 'POST'
    );
    await toggle.click();
    await collapsedPreferenceSaved;
    await expect(wrapper).toHaveClass(/sidebar-collapsed/);

    const employeesToggle = page.locator('#nav-toggle-employees');
    const employeesMenu = page.locator('#nav-menu-employees');
    if (await employeesToggle.getAttribute('aria-expanded') === 'true') {
        await employeesToggle.click();
    }
    await employeesToggle.click();
    await expect(employeesToggle).toHaveAttribute('aria-expanded', 'true');
    await expect(employeesMenu).toBeVisible();
    await expect(employeesMenu.locator('a[title="All Employees"]')).toBeVisible();
    await employeesMenu.locator('a[title="All Employees"]').click();
    await expect(page).toHaveURL(/\/employees\/index\.php/);
    await expect(page.locator('#app-wrapper')).toHaveClass(/sidebar-collapsed/);
    await expect(page.locator('#sidebar a.active')).toContainText('All Employees');

    await page.reload();
    await expect(page.locator('#app-wrapper')).toHaveClass(/sidebar-collapsed/);
    expect(pageErrors).toEqual([]);
    expect(consoleErrors).toEqual([]);

    await page.goto('/settings/sidebar-menu.php');
    await page.locator('#sidebar-organization-toggle').uncheck();
    await page.getByRole('button', { name: /Save Visibility/ }).click();
    await expect(page.getByRole('alert')).toContainText('Sidebar visibility settings saved.');
    await page.goto('/index.php');
    await expect(page.locator('#nav-toggle-organization')).toHaveCount(0);

    await page.goto('/settings/sidebar-menu.php');
    await page.locator('#sidebar-organization-toggle').check();
    await page.getByRole('button', { name: /Save Visibility/ }).click();
    await expect(page.getByRole('alert')).toContainText('Sidebar visibility settings saved.');
    await page.goto('/index.php');
    const organizationToggle = page.locator('#nav-toggle-organization');
    await expect(organizationToggle).toBeVisible();
    await organizationToggle.click();
    await expect(page.locator('#nav-menu-organization a[title="Departments"]')).toBeVisible();
});

test('Sidebar Menu Management stays permanent and cannot be configured or reset away', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);

    const permanentLink = page.locator('#sidebar a[title="Sidebar Menu Management"]');
    const settingsToggle = page.locator('#nav-toggle-settings');
    if (await settingsToggle.getAttribute('aria-expanded') === 'false') {
        await settingsToggle.click();
    }
    await expect(permanentLink).toBeVisible();

    await page.goto('/settings/sidebar-menu.php');
    await expect(page.locator('input[name="visible[settings.sidebar]"]')).toHaveCount(0);
    await page.locator('#sidebar-settings-toggle').uncheck();
    await page.locator('form').evaluate((form) => {
        const forgedInput = document.createElement('input');
        forgedInput.type = 'hidden';
        forgedInput.name = 'visible[settings.sidebar]';
        forgedInput.value = '0';
        form.appendChild(forgedInput);
    });
    await page.getByRole('button', { name: /Save Visibility/ }).click();
    await expect(page.getByRole('alert')).toContainText('Sidebar visibility settings saved.');
    await page.goto('/index.php');
    await expect(settingsToggle).toBeVisible();
    if (await settingsToggle.getAttribute('aria-expanded') === 'false') {
        await settingsToggle.click();
    }
    await expect(permanentLink).toBeVisible();
    await expect(page.locator('#sidebar a[title="Company Details"]')).toHaveCount(0);
    await page.reload();
    if (await settingsToggle.getAttribute('aria-expanded') === 'false') {
        await settingsToggle.click();
    }
    await expect(permanentLink).toBeVisible();

    await page.goto('/settings/sidebar-menu.php');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: /Restore Defaults/ }).click();
    await expect(page.getByRole('alert')).toContainText('Default sidebar visibility restored.');
    await page.goto('/index.php');
    if (await settingsToggle.getAttribute('aria-expanded') === 'false') {
        await settingsToggle.click();
    }
    await expect(permanentLink).toBeVisible();
    await page.reload();
    if (await settingsToggle.getAttribute('aria-expanded') === 'false') {
        await settingsToggle.click();
    }
    await expect(permanentLink).toBeVisible();
    await permanentLink.click();
    await expect(page).toHaveURL(/\/settings\/sidebar-menu\.php/);

    await page.goto('/actions/logout.php');
    await signIn(page, process.env.NHL_TEST_OFFICER_EMAIL || 'test-officer@example.test',
        process.env.NHL_TEST_OFFICER_PASSWORD || 'TestOnlyOfficer!2026');
    await expect(page.locator('#sidebar a[title="Sidebar Menu Management"]')).toHaveCount(0);
    const deniedResponse = await page.goto('/settings/sidebar-menu.php');
    expect(deniedResponse.status()).toBe(403);
    await expect(page.getByText('Access denied. HR Administrator role required.')).toBeVisible();

    await page.goto('/actions/logout.php');
    await signIn(page, adminEmail, adminPassword);
    const adminSettingsToggle = page.locator('#nav-toggle-settings');
    if (await adminSettingsToggle.getAttribute('aria-expanded') === 'false') {
        await adminSettingsToggle.click();
    }
    await expect(page.locator('#sidebar a[title="Sidebar Menu Management"]')).toBeVisible();
});

test('sidebar titles are bold and HR Administration is only in the admin profile menu', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);

    const sidebar = page.locator('#sidebar');
    const titleWeights = await sidebar.locator('.nav-section-title').evaluateAll((titles) =>
        titles.map((title) => window.getComputedStyle(title).fontWeight)
    );
    expect(titleWeights.length).toBeGreaterThan(0);
    expect(titleWeights.every((weight) => Number(weight) >= 700)).toBeTruthy();
    await expect(sidebar.getByText('HR Administration', { exact: true })).toHaveCount(0);

    await page.locator('#hr-admin-profile-menu').click();
    const adminLink = page.locator('.dropdown-menu.show').getByRole('link', { name: 'HR Administration' });
    await expect(adminLink).toHaveAttribute('href', '/settings/users.php');
    await expect(page.locator('.dropdown-menu.show').getByRole('link', { name: 'My Profile' })).toHaveAttribute('href', '/settings/profile.php');

    const employeesToggle = page.locator('#nav-toggle-employees');
    const employeesMenu = page.locator('#nav-menu-employees');
    await expect(employeesToggle).toHaveAttribute('aria-expanded', 'false');
    await employeesToggle.click();
    await expect(employeesToggle).toHaveAttribute('aria-expanded', 'true');
    await expect(employeesMenu).toBeVisible();
});

test('mobile navigation and core pages fit representative viewport widths', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);

    for (const viewport of [
        { width: 320, height: 568 },
        { width: 360, height: 640 },
        { width: 375, height: 812 },
        { width: 390, height: 844 },
        { width: 414, height: 896 },
        { width: 667, height: 375 },
        { width: 844, height: 390 },
        { width: 768, height: 1024 },
        { width: 1024, height: 768 },
        { width: 1366, height: 768 },
    ]) {
        await page.setViewportSize(viewport);
        await page.goto('/index.php');

        const pageWidth = await page.evaluate(() => ({
            viewport: document.documentElement.clientWidth,
            document: document.documentElement.scrollWidth,
            body: document.body.scrollWidth,
        }));
        expect(pageWidth.document, `document overflow at ${viewport.width}px`).toBeLessThanOrEqual(pageWidth.viewport);
        expect(pageWidth.body, `body overflow at ${viewport.width}px`).toBeLessThanOrEqual(pageWidth.viewport);

        if (viewport.width < 992) {
            const toggle = page.locator('#sidebar-toggle');
            await expect(toggle).toBeVisible();
            await toggle.click();
            await expect(page.locator('#sidebar')).toHaveClass(/show/);
            await expect(page.locator('#sidebar-backdrop')).toHaveClass(/show/);

            const close = page.locator('#sidebar-mobile-close');
            await expect(close).toBeVisible();
            await close.click();
            await expect(page.locator('#sidebar')).not.toHaveClass(/show/);
        }
    }

    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/employees/index.php');
    await expect(page.locator('form[method="get"]').first()).toBeVisible();
    await expect(page.locator('input[name="search"]').first()).toBeVisible();

    const employeePageWidth = await page.evaluate(() => ({
        viewport: document.documentElement.clientWidth,
        document: document.documentElement.scrollWidth,
    }));
    expect(employeePageWidth.document).toBeLessThanOrEqual(employeePageWidth.viewport);

    await page.goto('/organization/departments.php');
    await expect(page.locator('input[name="search"]')).toBeVisible();
    await expect(page.locator('select[name="status"]')).toBeVisible();
});

test('attendance Excel templates, import preview, confirmation and export work', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const employeeName = `Attendance Excel${suffix}`;

    await page.goto('/employees/create.php');
    await page.locator('input[name="first_name"]').fill('Attendance');
    await page.locator('input[name="last_name"]').fill(`Excel${suffix}`);
    await page.locator('select[name="gender"]').selectOption('OTHER');
    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('select[name="position_id"]').selectOption({ label: 'Test Analyst' });
    await page.locator('input[name="employment_date"]').fill('2026-12-01');
    await page.locator('input[name="basic_salary"]').fill('1000000');
    await page.getByRole('button', { name: /Save Employee/ }).click();
    await expect(page.getByRole('heading', { name: employeeName, exact: true })).toBeVisible();
    const employeeNumber = (await page.getByRole('alert').textContent()).match(/Employee (NHL-\d+)/)[1];

    await page.goto('/attendance/excel.php?mode=import');
    const templateDownloadPromise = page.waitForEvent('download');
    await page.goto('/attendance/excel.php?action=template&template_type=DAILY&start_date=2026-12-14').catch(() => {});
    const templateDownload = await templateDownloadPromise;
    expect(templateDownload.suggestedFilename()).toContain('daily_attendance_template');

    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'nhl-attendance-'));
    const importPath = path.join(directory, 'attendance.xlsx');
    const createScript = path.join(directory, 'create-attendance.php');
    fs.writeFileSync(createScript,
        "<?php\n" +
        "require " + JSON.stringify(path.join(process.cwd(), 'vendor/autoload.php')) + ";\n" +
        "use PhpOffice\\PhpSpreadsheet\\Spreadsheet;\n" +
        "use PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx;\n" +
        "$s=new Spreadsheet();$sh=$s->getActiveSheet();\n" +
        "$sh->fromArray(['Employee ID','Employee Name','Department','Date','Check In','Check Out','Shift','Status','Remarks'],null,'A1');\n" +
        "$sh->fromArray([$argv[1],'Attendance Excel" + suffix + "','Test Department','2026-12-14','08:00','17:00','DEFAULT','PRESENT','Import test'],null,'A2');\n" +
        "(new Xlsx($s))->save($argv[2]);\n"
    );
    const phpBinary = process.env.PHP_BINARY || 'php';
    execFileSync(phpBinary, [createScript, employeeNumber, importPath]);

    await page.goto('/attendance/excel.php?mode=import');
    const uploadForm = page.locator('form[method="post"]').first();
    await uploadForm.locator('input[name="attendance_file"]').setInputFiles(importPath);
    await uploadForm.locator('input[name="period_start"]').fill('2026-12-14');
    await uploadForm.getByRole('button', { name: 'Upload & Validate' }).click();
    await expect(page).toHaveURL(/import_id=\d+/);
    await expect(page.getByRole('table').getByText('Valid', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Confirm Import' })).toBeVisible();
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Confirm Import' }).click();
    await expect(page.getByRole('alert')).toContainText('Attendance import complete');

    await page.goto('/attendance/reports.php');
    await page.locator('input[name="search"]').fill(employeeNumber);
    await page.locator('input[name="start_date"]').fill('2026-12-14');
    await page.locator('input[name="end_date"]').fill('2026-12-14');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(page.getByRole('row').filter({ hasText: employeeName })).toBeVisible();

    await page.goto('/attendance/excel.php?mode=export');
    await page.locator('input[name="employee_number"]').fill(employeeNumber);
    await page.locator('input[name="start_date"]').fill('2026-12-14');
    await page.locator('input[name="end_date"]').fill('2026-12-14');
    const exportDownloadPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Download Excel Export' }).click();
    const exportDownload = await exportDownloadPromise;
    expect(exportDownload.suggestedFilename()).toContain('nhl_attendance_export');
    const exportPath = await exportDownload.path();
    expect(exportPath).toBeTruthy();

    const readerScript = path.join(directory, 'read-attendance.php');
    fs.writeFileSync(readerScript,
        "<?php\n" +
        "require " + JSON.stringify(path.join(process.cwd(), 'vendor/autoload.php')) + ";\n" +
        "use PhpOffice\\PhpSpreadsheet\\IOFactory;\n" +
        "$s=IOFactory::load($argv[1]);echo $s->getActiveSheet()->getCell('A5')->getValue();\n"
    );
    const exportedEmployeeNumber = execFileSync(phpBinary, [readerScript, exportPath]).toString().trim();
    expect(exportedEmployeeNumber).toBe(employeeNumber);
});

test('data viewing pages expose filters, pagination and report controls', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const paths = [
        '/organization/departments.php',
        '/organization/positions.php',
        '/organization/job-grades.php',
        '/allowances/types.php',
        '/allowances/employee-allowances.php',
        '/deductions/types.php',
        '/deductions/employee-deductions.php',
        '/salary/structures.php',
        '/salary/adjustments.php',
        '/payroll/monthly.php',
        '/payroll/history.php',
        '/payments/payments.php',
        '/payments/history.php',
        '/employment/contracts.php',
        '/employment/contract-templates.php',
        '/employment/promotions.php',
        '/employment/transfers.php',
        '/employment/terminations.php',
        '/settings/users.php',
        '/settings/tax-rules.php',
        '/payslips/generate.php',
        '/advances/repayments.php',
    ];

    for (const path of paths) {
        const response = await page.goto(path);
        expect(response.ok(), path).toBeTruthy();
        await expect(page.locator('form[method="get"]').first()).toBeVisible();
        await expect(page.locator('select[name="per_page"]').first()).toBeVisible();
    }

    await page.goto('/organization/departments.php');
    await page.locator('input[name="search"]').fill('Test');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(page).toHaveURL(/search=Test/);
    await page.locator('form[method="get"]').first().locator('select[name="per_page"]').selectOption('all');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(page).toHaveURL(/per_page=all/);
    await expect(page.getByRole('link', { name: 'Print All Filtered Results' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Export CSV' })).toBeVisible();
});

test('deduction types support create, edit and deactivate workflows', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/deductions/types.php');

    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const originalName = `Browser Deduction ${suffix}`;
    const updatedName = `Updated Deduction ${suffix}`;
    const form = page.locator('form[method="post"]').first();

    await form.locator('input[name="name"]').fill(originalName);
    await form.locator('select[name="category"]').selectOption('LOAN');
    await form.locator('select[name="calculation_method"]').selectOption('FIXED');
    await form.locator('input[name="default_amount"]').fill('25000');
    await form.getByRole('button', { name: 'Add Deduction Type' }).click();
    await expect(page.getByRole('alert')).toContainText('created.');

    let row = page.getByRole('row').filter({ hasText: originalName });
    await row.getByRole('link', { name: 'Edit' }).click();
    await page.locator('input[name="name"]').fill(updatedName);
    await page.locator('input[name="default_amount"]').fill('30000');
    await page.getByRole('button', { name: 'Update Deduction Type' }).click();
    await expect(page.getByRole('alert')).toContainText('updated.');

    row = page.getByRole('row').filter({ hasText: updatedName });
    await expect(row).toContainText('Loan');
    page.once('dialog', (dialog) => dialog.accept());
    await row.getByRole('button', { name: 'Deactivate' }).click();
    await expect(page.getByRole('alert')).toContainText('deactivated.');
    await expect(page.getByRole('row').filter({ hasText: updatedName })).toContainText('Inactive');
});

test('salary tax rules support create, edit and deactivate workflows', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/settings/tax-rules.php');

    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const originalName = `Browser PAYE ${suffix}`;
    const updatedName = `Updated PAYE ${suffix}`;
    const form = page.locator('form[method="post"]').first();

    await form.locator('input[name="name"]').fill(originalName);
    await form.locator('select[name="tax_type"]').selectOption('PAYE');
    await form.locator('input[name="tax_level"]').fill('1');
    await form.locator('input[name="minimum_taxable_amount"]').fill('0');
    await form.locator('input[name="tax_rate"]').fill('10');
    await form.locator('select[name="calculation_base"]').selectOption('BASIC_PAY');
    await form.getByRole('button', { name: 'Add Tax Rule' }).click();
    await expect(page.getByRole('alert')).toContainText('created.');

    let row = page.getByRole('row').filter({ hasText: originalName });
    await row.getByRole('link', { name: 'Edit' }).click();
    await page.locator('input[name="name"]').fill(updatedName);
    await page.locator('input[name="tax_rate"]').fill('15');
    await page.getByRole('button', { name: 'Update Tax Rule' }).click();
    await expect(page.getByRole('alert')).toContainText('updated.');

    row = page.getByRole('row').filter({ hasText: updatedName });
    await expect(row).toContainText('15.0000%');
    page.once('dialog', (dialog) => dialog.accept());
    await row.getByRole('button', { name: 'Deactivate' }).click();
    await expect(page.getByRole('alert')).toContainText('deactivated.');
    await expect(page.getByRole('row').filter({ hasText: updatedName })).toContainText('Inactive');
});

test('employee report applies filters and exports all matching rows', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/reports/employees.php');
    await expect(page.getByRole('heading', { name: 'Employee Reports' })).toBeVisible();

    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('form.no-print select[name="per_page"]').selectOption('10');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(page).toHaveURL(/department_id=/);
    await expect(page.getByRole('link', { name: 'Print All Filtered Results' })).toBeVisible();

    const filteredCount = Number((await page.locator('.row.g-3.mb-3 .card').first().locator('.fs-4').innerText()).replace(/,/g, ''));
    await page.context().addInitScript(() => {
        window.__printCallCount = 0;
        window.print = () => { window.__printCallCount += 1; };
    });
    const printPopupPromise = page.waitForEvent('popup');
    await page.getByRole('link', { name: 'Print All Filtered Results' }).click();
    const printPage = await printPopupPromise;
    await expect(printPage).toHaveURL(/department_id=.*print=all/);
    await expect.poll(() => printPage.evaluate(() => window.__printCallCount)).toBe(1);
    await expect(printPage.locator('table tbody tr')).toHaveCount(filteredCount);
    await expect(printPage.locator('.report-print-header')).toContainText('Department: Test Department');
    await printPage.emulateMedia({ media: 'print' });
    await expect(printPage.locator('.no-print').first()).toBeHidden();
    await expect(printPage.locator('.table-responsive').first()).toHaveCSS('overflow-x', 'visible');
    const filteredPdf = await printPage.pdf({ printBackground: true });
    expect(filteredPdf.slice(0, 4).toString()).toBe('%PDF');

    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Export CSV' }).click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toContain('nhl_employee_report');
    const csvContent = fs.readFileSync(await download.path(), 'utf8').replace(/^\uFEFF/, '');
    expect(csvContent.trim().split(/\r?\n/)).toHaveLength(filteredCount + 1);

    await page.locator('select[name="position_id"]').selectOption({ label: 'Test Analyst' });
    await page.locator('select[name="status"]').selectOption('ACTIVE');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    const multiFilterPrintPopup = page.waitForEvent('popup');
    await page.getByRole('link', { name: 'Print All Filtered Results' }).click();
    const multiFilterPrintPage = await multiFilterPrintPopup;
    await expect(multiFilterPrintPage.locator('.report-print-header')).toContainText('Department: Test Department');
    await expect(multiFilterPrintPage.locator('.report-print-header')).toContainText('Position: Test Analyst');
    await expect(multiFilterPrintPage.locator('.report-print-header')).toContainText('Employment Status: Active');
    await expect(multiFilterPrintPage.locator('.report-print-header')).not.toContainText('Employment Type:');
    const multiFilterCount = Number((await page.locator('.row.g-3.mb-3 .card').first().locator('.fs-4').innerText()).replace(/,/g, ''));
    await expect(multiFilterPrintPage.locator('table tbody tr')).toHaveCount(multiFilterCount);
});

test('monthly payroll signing sheets keep separate salary and position formats', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/payroll/monthly.php');

    const existingPeriods = await page.locator('table tbody tr td:first-child').allTextContents();
    const monthNames = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];
    const now = new Date();
    let selectedPeriod = null;
    for (let offset = 0; offset < 24; offset++) {
        const candidate = new Date(now.getFullYear(), now.getMonth() + offset, 1);
        if (candidate.getFullYear() > now.getFullYear() + 1) continue;
        const label = `${monthNames[candidate.getMonth()]} ${candidate.getFullYear()}`;
        if (!existingPeriods.some((period) => period.trim() === label)) {
            selectedPeriod = { month: candidate.getMonth() + 1, year: candidate.getFullYear() };
            break;
        }
    }
    expect(selectedPeriod).toBeTruthy();

    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const employeeName = `Payslip Test${suffix}`;
    await page.goto('/employees/create.php');
    await page.locator('input[name="first_name"]').fill('Payslip');
    await page.locator('input[name="last_name"]').fill(`Test${suffix}`);
    await page.locator('select[name="gender"]').selectOption('OTHER');
    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('select[name="position_id"]').selectOption({ label: 'Test Analyst' });
    await page.locator('input[name="employment_date"]').fill(new Date().toISOString().slice(0, 10));
    await page.locator('input[name="basic_salary"]').fill('1000000');
    await page.getByRole('button', { name: /Save Employee/ }).click();
    await expect(page.getByRole('heading', { name: employeeName, exact: true })).toBeVisible();

    await page.getByRole('tab', { name: 'Compensation' }).click();
    const settingsForm = page.locator('form').filter({
        has: page.locator('input[name="action"][value="update_payroll_settings"]'),
    });
    await settingsForm.locator('select[name="paye_applicable"]').selectOption('NO');
    await settingsForm.locator('select[name="nssf_applicable"]').selectOption('YES');
    await settingsForm.getByRole('button', { name: 'Save Payroll Settings' }).click();
    await expect(page.getByRole('alert')).toContainText('Employee payroll settings updated.');

    await page.goto('/payroll/prepare.php');
    await page.locator('select[name="month"]').selectOption(String(selectedPeriod.month));
    await page.locator('select[name="year"]').selectOption(String(selectedPeriod.year));
    await page.getByRole('button', { name: 'Preview Eligible Employees' }).click();
    await expect(page.getByText(employeeName)).toBeVisible();
    await page.getByRole('button', { name: 'Prepare for Approval' }).click();

    await expect(page).toHaveURL(/\/payroll\/view\.php\?id=\d+/);
    await expect(page.locator('thead th')).toHaveText([
        'Employee',
        'Dept',
        'Basic',
        'Allow.',
        'Gross',
        'Deduct.',
        'PAYE',
        'NSSF',
        'Other Deductions',
        'Advance',
        'Net',
        'Status',
        'Actions',
    ]);
    const payrollEmployeeRow = page.locator('tbody tr').filter({ hasText: employeeName });
    await expect(payrollEmployeeRow).toContainText('Active');
    await expect(payrollEmployeeRow.locator('td').nth(6)).toContainText('Not Applicable');
    await expect(payrollEmployeeRow.locator('td').nth(7)).toContainText('0 UGX');
    await expect(payrollEmployeeRow.locator('td').nth(7)).toContainText('Employer: 100,000 UGX');
    await page.locator('input[name="search"]').fill(employeeName);
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(page).toHaveURL(/search=/);
    await page.locator('form[method="get"]').first().locator('select[name="per_page"]').selectOption('all');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(page).toHaveURL(/per_page=all/);
    await expect(page.locator('tbody tr').filter({ hasText: employeeName })).toHaveCount(1);
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Approve Payroll' }).click();
    await expect(page.getByRole('alert')).toContainText('Payroll approved.');
    const periodId = new URL(page.url()).searchParams.get('id');
    await page.goto(`/payslips/generate.php?period_id=${periodId}`);

    await expect(page.getByRole('link', { name: 'Salary and Signature Sheet' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Employee Position and Payment Acknowledgement Sheet' })).toBeVisible();
    const employeeRow = page.getByRole('row').filter({ hasText: employeeName });

    const individualPayslipPopup = page.waitForEvent('popup');
    await employeeRow.getByRole('link', { name: 'View / Print' }).click();
    const individualPayslip = await individualPayslipPopup;
    await expect(individualPayslip).toHaveTitle(new RegExp(`Payslip.*${employeeName}`));
    await expect(individualPayslip.locator('.payslip-card')).toBeVisible();
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Employee Name');
    await expect(individualPayslip.locator('.payslip-card')).toContainText(employeeName);
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Employee Number');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Department / Position');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Test Department');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Test Analyst');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Earnings');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Basic Salary');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Gross Salary');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Deductions');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Net Pay');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('HR Authorised Signature');
    await expect(individualPayslip.locator('.payslip-card')).toContainText('Employee Acknowledgement');

    await individualPayslip.evaluate(() => {
        window.__printCallCount = 0;
        window.print = () => { window.__printCallCount += 1; };
    });
    await individualPayslip.getByRole('button', { name: 'Print / Save as PDF' }).click();
    await expect.poll(() => individualPayslip.evaluate(() => window.__printCallCount)).toBe(1);
    await individualPayslip.emulateMedia({ media: 'print' });
    const individualPdf = await individualPayslip.pdf({ printBackground: true });
    expect(individualPdf.slice(0, 4).toString()).toBe('%PDF');

    const payrollEntryCount = await page.locator('table tbody tr').count();
    const salaryBatchUrl = await page.getByRole('link', { name: 'Salary and Signature Sheet' }).getAttribute('href');
    await page.goto(salaryBatchUrl);
    await expect(page.locator('tbody tr')).toHaveCount(payrollEntryCount);
    await expect(page.locator('thead th')).toHaveText(['Employee', 'Basic Pay', 'Status', 'Sign']);
    const salaryBatchRow = page.locator('tbody tr').filter({ hasText: employeeName });
    await expect(salaryBatchRow).toContainText('Unpaid');
    await expect(salaryBatchRow).not.toContainText('Active');
    const salaryBatchPdf = await page.pdf({ printBackground: true });
    expect(salaryBatchPdf.slice(0, 4).toString()).toBe('%PDF');

    const positionBatchUrl = `/payslips/view.php?period_id=${periodId}&type=position`;
    await page.goto(positionBatchUrl);
    await expect(page.locator('tbody tr')).toHaveCount(payrollEntryCount);
    await expect(page.locator('thead th')).toHaveText(['Employee', 'Position', 'Status', 'Sign']);
    const positionBatchRow = page.locator('tbody tr').filter({ hasText: employeeName });
    await expect(positionBatchRow).toContainText('Unpaid');
    await expect(positionBatchRow).not.toContainText('Active');
    expect(await page.locator('body').innerText()).not.toMatch(/basic pay|basic salary|gross salary|allowances|deductions|net salary/i);
    const positionBatchPdf = await page.pdf({ printBackground: true });
    expect(positionBatchPdf.slice(0, 4).toString()).toBe('%PDF');

    await page.goto(`/payroll/view.php?id=${periodId}`);
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Mark All Paid' }).click();
    await expect(page.getByRole('alert')).toContainText('marked as paid.');
    await page.goto(`/payslips/view.php?period_id=${periodId}&type=salary`);
    await expect(page.locator('tbody tr').filter({ hasText: employeeName })).toContainText('Paid');
    await expect(page.locator('tbody tr').filter({ hasText: employeeName })).not.toContainText('Active');
    await page.goto(`/payslips/view.php?period_id=${periodId}&type=position`);
    await expect(page.locator('tbody tr').filter({ hasText: employeeName })).toContainText('Paid');
    await expect(page.locator('tbody tr').filter({ hasText: employeeName })).not.toContainText('Active');

    await page.goto('/reports/employees.php');
    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('select[name="status"]').selectOption('ACTIVE');
    await page.locator('select[name="period_id"]').selectOption({ label: `${monthNames[selectedPeriod.month - 1]} ${selectedPeriod.year}` });
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    await page.locator('select[name="payment_status"]').selectOption('PAID');
    await page.getByRole('button', { name: 'Apply Filters' }).click();
    const paymentCount = Number((await page.locator('.row.g-3.mb-3 .card').first().locator('.fs-4').innerText()).replace(/,/g, ''));
    const paymentPrintPopup = page.waitForEvent('popup');
    await page.getByRole('link', { name: 'Print All Filtered Results' }).click();
    const paymentPrintPage = await paymentPrintPopup;
    await expect(paymentPrintPage.locator('.report-print-header')).toContainText('Payment Acknowledgement Report');
    await expect(paymentPrintPage.locator('.report-print-header')).toContainText('Payment Status: Paid');
    await expect(paymentPrintPage.locator('.report-print-header')).toContainText('Employment Status: Active');
    await expect(paymentPrintPage.locator('table tbody tr')).toHaveCount(paymentCount);
    await expect(paymentPrintPage.locator('table tbody tr').filter({ hasText: employeeName })).toHaveCount(1);
    const paymentCsvDownload = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Export CSV' }).click();
    const paymentCsv = await paymentCsvDownload;
    const paymentCsvContent = fs.readFileSync(await paymentCsv.path(), 'utf8').replace(/^\uFEFF/, '');
    expect(paymentCsvContent.trim().split(/\r?\n/)).toHaveLength(paymentCount + 1);
});

test('allowance assignment rejects overlaps and can be ended before replacement', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const suffix = crypto.randomBytes(4).toString('hex').toUpperCase();
    const allowanceName = `Automation Allowance ${suffix}`;

    await page.goto('/allowances/types.php');
    await page.locator('input[name="name"]').fill(allowanceName);
    await page.locator('input[name="default_amount"]').fill('50000');
    await page.getByRole('button', { name: /Add Allowance Type/ }).click();
    await expect(page.getByRole('alert')).toContainText('created.');
    const allowanceRow = page.getByRole('row').filter({ hasText: allowanceName });
    const allowanceCode = (await allowanceRow.locator('td').first().textContent()).trim();

    await page.goto('/employees/create.php');
    await page.locator('input[name="first_name"]').fill('Assignment');
    await page.locator('input[name="last_name"]').fill(`Test${suffix}`);
    await page.locator('select[name="gender"]').selectOption('OTHER');
    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('select[name="position_id"]').selectOption({ label: 'Test Analyst' });
    await page.locator('input[name="basic_salary"]').fill('1000000');
    await page.getByRole('button', { name: /Save Employee/ }).click();

    await expect(page.getByRole('heading', { name: new RegExp(`Assignment Test${suffix}`) })).toBeVisible();
    const employeeId = new URL(page.url()).searchParams.get('id');
    expect(employeeId).toBeTruthy();

    await page.goto(`/allowances/employee-allowances.php?employee_id=${employeeId}`);
    const assignmentForm = page.locator('form[method="post"]').first();
    await assignmentForm.locator('select[name="allowance_type_id"]').selectOption({ label: `${allowanceName} (${allowanceCode})` });
    await page.locator('input[name="amount"]').fill('50000');
    const startDate = await page.locator('input[name="effective_date"]').inputValue();
    await page.getByRole('button', { name: /Assign Allowance/ }).click();
    await expect(page.getByRole('alert')).toContainText('Allowance assigned to 1 employee');

    await assignmentForm.locator('select[name="allowance_type_id"]').selectOption({ label: `${allowanceName} (${allowanceCode})` });
    await page.locator('input[name="amount"]').fill('60000');
    await page.getByRole('button', { name: /Assign Allowance/ }).click();
    await expect(page.getByRole('alert')).toContainText('overlapping allowance assignment');

    const assignmentRow = page.getByRole('row').filter({ hasText: allowanceCode });
    await assignmentRow.locator('input[name="end_date"]').fill(startDate);
    await assignmentRow.getByRole('button', { name: 'End' }).click();
    await expect(page.getByRole('alert')).toContainText('Allowance assignment ended.');
    await expect(assignmentRow).toContainText('Ended');

    const replacementDate = new Date(`${startDate}T00:00:00Z`);
    replacementDate.setUTCDate(replacementDate.getUTCDate() + 1);
    const replacementStart = replacementDate.toISOString().slice(0, 10);
    await assignmentForm.locator('select[name="allowance_type_id"]').selectOption({ label: `${allowanceName} (${allowanceCode})` });
    await page.locator('input[name="amount"]').fill('60000');
    await page.locator('input[name="effective_date"]').fill(replacementStart);
    await page.getByRole('button', { name: /Assign Allowance/ }).click();
    await expect(page.getByRole('alert')).toContainText('Allowance assigned to 1 employee');
});

test('bulk import creates each missing department position once and reports reused and invalid positions', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'nhl-position-import-'));
    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const csvPath = path.join(directory, 'employees.csv');
    const verifyScript = path.join(directory, 'verify-import.php');
    const title = `New Bulk Role ${suffix}`;
    const departmentName = `New Import Department ${suffix}`;
    const otherDepartmentName = `Other Import Department ${suffix}`;
    const invalidDepartmentName = `Invalid Import Department ${suffix}`;
    const phoneSuffix = String(100000 + Math.floor(Math.random() * 800000));
    const lastNames = [`NewOne${suffix}`, `NewTwo${suffix}`, `Existing${suffix}`, `Missing${suffix}`, `OtherDepartment${suffix}`];
    const rows = [
        [ '', 'Bulk', lastNames[0], 'OTHER', `POSITION-${suffix}-1`, `+256701${phoneSuffix}`, `position1${suffix.toLowerCase()}@example.test`, `  ${departmentName}  `, `  New   Bulk Role ${suffix}  `, 'Test Grade', '10/12/2026', 'Permanent', 'Active', '1000000' ],
        [ '', 'Bulk', lastNames[1], 'OTHER', `POSITION-${suffix}-2`, `+256702${phoneSuffix}`, `position2${suffix.toLowerCase()}@example.test`, departmentName.toLowerCase(), `new bulk role ${suffix}`, 'Test Grade', '10/12/2026', 'Permanent', 'Active', '1000000' ],
        [ '', 'Bulk', lastNames[2], 'OTHER', `POSITION-${suffix}-3`, `+256703${phoneSuffix}`, `position3${suffix.toLowerCase()}@example.test`, 'Test Department', ' test analyst ', 'Test Grade', '10/12/2026', 'Permanent', 'Active', '1000000' ],
        [ '', 'Bulk', lastNames[3], 'OTHER', `POSITION-${suffix}-4`, `+256704${phoneSuffix}`, `position4${suffix.toLowerCase()}@example.test`, invalidDepartmentName, '', 'Test Grade', '10/12/2026', 'Permanent', 'Active', '1000000' ],
        [ '', 'Bulk', lastNames[4], 'OTHER', `POSITION-${suffix}-5`, `+256705${phoneSuffix}`, `position5${suffix.toLowerCase()}@example.test`, otherDepartmentName, title, 'Test Grade', '10/12/2026', 'Permanent', 'Active', '1000000' ],
    ];
    const csv = [
        'Employee Number,Employee First Name,Employee Last Name,Gender,National ID,Phone Number,Email Address,Department,Position,Job Grade,Employment Date,Employment Type,Employment Status,Basic Salary',
        ...rows.map((row) => row.join(',')),
    ].join('\r\n');
    fs.writeFileSync(csvPath, csv, 'utf8');

    fs.writeFileSync(verifyScript,
        "<?php\n" +
        "require " + JSON.stringify(path.join(process.cwd(), 'config', 'database.php')) + ";\n" +
        "$employees = db_fetch_all(\"SELECT e.last_name, e.department_id, e.position_id, e.job_grade_id AS employee_grade_id, e.basic_salary, p.title, p.department_id AS position_department_id, p.job_grade_id AS position_grade_id, d.name AS department_name FROM employees e JOIN positions p ON p.id = e.position_id JOIN departments d ON d.id = e.department_id WHERE e.last_name IN (?, ?, ?, ?) ORDER BY e.last_name\", array_slice($argv, 1, 4));\n" +
        "$departmentCounts = []; foreach (array_slice($argv, 5, 3) as $name) { $departmentCounts[] = (int) db_fetch_scalar(\"SELECT COUNT(*) FROM departments WHERE LOWER(TRIM(name)) = LOWER(?)\", [$name]); }\n" +
        "$positionCounts = []; foreach (array_slice($argv, 8, 2) as $name) { $positionCounts[] = (int) db_fetch_scalar(\"SELECT COUNT(*) FROM positions p JOIN departments d ON d.id = p.department_id WHERE p.title = ? AND d.name = ?\", [$argv[10], $name]); }\n" +
        "echo json_encode(['employees' => $employees, 'department_counts' => $departmentCounts, 'position_counts' => $positionCounts]);\n"
    );

    try {
        const phpBinary = process.env.PHP_BINARY || 'php';
        await page.goto('/employees/bulk-import.php');
        await page.locator('input[name="import_file"]').setInputFiles(csvPath);
        await page.getByRole('button', { name: 'Upload & Preview' }).click();
        await expect(page.getByText('Valid Rows Ready to Import (4)')).toBeVisible();
        await expect(page.getByText('Errors Found (1 rows)')).toBeVisible();
        const newPositionRows = page.getByRole('row').filter({ hasText: title });
        await expect(newPositionRows).toHaveCount(3);
        await expect(newPositionRows.first()).toContainText('new on confirm');
        const newDepartmentRows = page.getByRole('row').filter({ hasText: departmentName });
        await expect(newDepartmentRows).toHaveCount(2);
        await expect(newDepartmentRows.first()).toContainText('new on confirm');

        await page.getByRole('button', { name: /Confirm Import/ }).click();
        await expect(page.locator('.toast').filter({ hasText: '4 employees imported; 2 new departments created; 1 existing departments reused; 2 new positions created; 1 existing positions reused; 1 employee rows failed.' })).toBeVisible();
        await expect(page.locator('.toast').filter({ hasText: 'Row 5: Position is required.' })).toBeVisible();

        const result = JSON.parse(execFileSync(
            phpBinary,
            [
                verifyScript,
                ...lastNames.filter((_, index) => index !== 3),
                departmentName,
                otherDepartmentName,
                invalidDepartmentName,
                departmentName,
                otherDepartmentName,
                title,
            ],
            {
                encoding: 'utf8',
                env: {
                    ...process.env,
                    APP_ENV: 'test',
                    NHL_DB_NAME: process.env.NHL_TEST_DB_NAME || 'nhl_hr_test',
                },
            }
        ));
        expect(result.department_counts).toEqual([1, 1, 0]);
        expect(result.position_counts).toEqual([1, 1]);
        expect(result.employees).toHaveLength(4);

        const byLastName = Object.fromEntries(result.employees.map((employee) => [employee.last_name, employee]));
        const firstNewPosition = byLastName[lastNames[0]];
        const secondNewPosition = byLastName[lastNames[1]];
        const existingPosition = byLastName[lastNames[2]];
        const otherDepartmentPosition = byLastName[lastNames[4]];
        expect(String(firstNewPosition.position_id)).toBe(String(secondNewPosition.position_id));
        expect(String(firstNewPosition.position_id)).not.toBe(String(otherDepartmentPosition.position_id));
        expect(firstNewPosition.title).toBe(title);
        expect(firstNewPosition.department_name).toBe(departmentName);
        expect(String(firstNewPosition.department_id)).toBe(String(firstNewPosition.position_department_id));
        expect(firstNewPosition.position_grade_id).toBeNull();
        expect(firstNewPosition.employee_grade_id).not.toBeNull();
        expect(Number(firstNewPosition.basic_salary)).toBe(1000000);
        expect(existingPosition.title).toBe('Test Analyst');
        expect(otherDepartmentPosition.department_name).toBe(otherDepartmentName);
        expect(String(otherDepartmentPosition.department_id)).toBe(String(otherDepartmentPosition.position_department_id));
        expect(otherDepartmentPosition.position_grade_id).toBeNull();
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('bulk import rolls back newly created departments and positions when salary validation fails', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'nhl-position-rollback-'));
    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const csvPath = path.join(directory, 'rollback.csv');
    const gradeScript = path.join(directory, 'grade.php');
    const verifyScript = path.join(directory, 'verify-rollback.php');
    const departmentName = `Rollback Department ${suffix}`;
    const positionName = `Rollback Position ${suffix}`;
    const gradeName = `Rollback Grade ${suffix}`;
    const lastName = `Rollback${suffix}`;
    const phoneSuffix = String(100000 + Math.floor(Math.random() * 800000));
    const phpBinary = process.env.PHP_BINARY || 'php';
    const testEnv = {
        ...process.env,
        APP_ENV: 'test',
        NHL_DB_NAME: process.env.NHL_TEST_DB_NAME || 'nhl_hr_test',
    };

    fs.writeFileSync(csvPath,
        'Employee Number,Employee First Name,Employee Last Name,Gender,National ID,Phone Number,Email Address,Department,Position,Job Grade,Employment Date,Employment Type,Employment Status,Basic Salary\r\n' +
        `,Rollback,${lastName},OTHER,ROLLBACK-${suffix},+256701${phoneSuffix},rollback${suffix.toLowerCase()}@example.test,${departmentName},${positionName},${gradeName},10/12/2026,Permanent,Active,1000000\r\n`,
        'utf8'
    );
    fs.writeFileSync(gradeScript,
        "<?php\n" +
        "require " + JSON.stringify(path.join(process.cwd(), 'config', 'database.php')) + ";\n" +
        "if ($argv[1] === 'create') { db_insert('INSERT INTO job_grades (name, level, min_salary, max_salary) VALUES (?, 90, 500000, 2000000)', [$argv[2]]); }\n" +
        "if ($argv[1] === 'tighten') { db_execute('UPDATE job_grades SET max_salary = 900000 WHERE name = ?', [$argv[2]]); }\n" +
        "if ($argv[1] === 'delete') { db_execute('DELETE FROM job_grades WHERE name = ?', [$argv[2]]); }\n"
    );
    fs.writeFileSync(verifyScript,
        "<?php\n" +
        "require " + JSON.stringify(path.join(process.cwd(), 'config', 'database.php')) + ";\n" +
        "$departmentCount = db_fetch_scalar('SELECT COUNT(*) FROM departments WHERE LOWER(TRIM(name)) = LOWER(?)', [$argv[1]]);\n" +
        "$positionCount = db_fetch_scalar('SELECT COUNT(*) FROM positions WHERE title = ?', [$argv[2]]);\n" +
        "$employeeCount = db_fetch_scalar('SELECT COUNT(*) FROM employees WHERE last_name = ?', [$argv[3]]);\n" +
        "$failedRows = db_fetch_scalar('SELECT failed_rows FROM bulk_import_logs WHERE file_name = ? ORDER BY id DESC LIMIT 1', ['rollback.csv']);\n" +
        "echo json_encode(['departments' => (int) $departmentCount, 'positions' => (int) $positionCount, 'employees' => (int) $employeeCount, 'failed_rows' => (int) $failedRows]);\n"
    );

    try {
        execFileSync(phpBinary, [gradeScript, 'create', gradeName], { env: testEnv });
        await page.goto('/employees/bulk-import.php');
        await page.locator('input[name="import_file"]').setInputFiles(csvPath);
        await page.getByRole('button', { name: 'Upload & Preview' }).click();
        await expect(page.getByText('Valid Rows Ready to Import (1)')).toBeVisible();

        execFileSync(phpBinary, [gradeScript, 'tighten', gradeName], { env: testEnv });
        await page.getByRole('button', { name: /Confirm Import/ }).click();
        await expect(page.locator('.toast').filter({
            hasText: '0 employees imported; 0 new departments created; 0 existing departments reused; 0 new positions created; 0 existing positions reused; 1 employee rows failed.',
        })).toBeVisible();
        await expect(page.locator('.toast').filter({ hasText: `Row 2: employee Rollback ${lastName}` })).toContainText('permitted salary range:');

        const result = JSON.parse(execFileSync(
            phpBinary,
            [verifyScript, departmentName, positionName, lastName],
            { encoding: 'utf8', env: testEnv }
        ));
        expect(result).toEqual({ departments: 0, positions: 0, employees: 0, failed_rows: 1 });
    } finally {
        execFileSync(phpBinary, [gradeScript, 'delete', gradeName], { env: testEnv });
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('friendly bulk import supports row editing, revalidation, create, and re-upload protection', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    await page.goto('/employees/bulk-import.php');

    const xlsxDownload = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Download Excel Template' }).click();
    await xlsxDownload;

    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'nhl-import-'));
    const csvPath = path.join(directory, 'employees.csv');
    const phoneSuffix = String(100000 + Math.floor(Math.random() * 800000));
    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const firstName = `Import${suffix}`;
    const correctedLastName = `Edited${suffix}`;
    const secondPhone = `+256702${String(100000 + Math.floor(Math.random() * 800000))}`;
    fs.writeFileSync(csvPath,
        'Employee Number,Employee First Name,Employee Last Name,Gender,Date of Birth,Nationality,National ID,Phone Number,Email Address,Department,Position,Job Grade,Employment Date,Employment Type,Employment Status,Basic Salary\r\n' +
        `,Bulk,${firstName},OTHER,12/05/1990,Ugandan,IMPORT-${suffix},+256701${phoneSuffix},bulk${suffix.toLowerCase()}@example.test,Test Department,Test Analyst,Test Grade,10/12/2026,Permanent,Active,1000000\r\n` +
        `,Bulk,Correction${suffix},FEMALE,10/04/1991,Ugandan,IMPORT2-${suffix},not-a-phone,correct${suffix.toLowerCase()}@example.test,Test Department,Test Analyst,Test Grade,11/12/2026,Permanent,Active,1100000\r\n`,
        'utf8'
    );

    await page.goto('/employees/bulk-import.php');
    await page.locator('input[name="import_file"]').setInputFiles(csvPath);
    await page.getByRole('button', { name: 'Upload & Preview' }).click();
    await expect(page.getByText('Valid Rows Ready to Import (1)')).toBeVisible();
    await expect(page.getByText('Errors Found (1 rows)')).toBeVisible();

    await page.getByRole('link', { name: 'Edit row 2' }).click();
    await page.getByLabel('Employee last name').fill(correctedLastName);
    await page.getByRole('button', { name: 'Save Changes & Revalidate' }).click();
    await expect(page.getByText('Valid Rows Ready to Import (1)')).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: `Bulk ${correctedLastName}` })).toBeVisible();

    await page.getByRole('link', { name: 'Edit row 3' }).click();
    await page.getByLabel('Phone number').fill(secondPhone);
    await page.getByRole('button', { name: 'Save Changes & Revalidate' }).click();
    await expect(page.getByText('Valid Rows Ready to Import (2)')).toBeVisible();
    await expect(page.getByText('Errors Found')).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: `Bulk ${correctedLastName}` })).toBeVisible();
    await page.getByRole('button', { name: /Confirm Import/ }).click();
    await expect(page.getByRole('alert')).toContainText('Bulk import complete');

    await page.goto('/employees/bulk-import.php');
    await page.locator('input[name="import_file"]').setInputFiles(csvPath);
    await page.getByRole('button', { name: 'Upload & Preview' }).click();
    await expect(page.getByText(/already imported successfully/i)).toBeVisible();
    await expect(page.getByRole('button', { name: /Confirm Import/ })).toHaveCount(0);

    fs.rmSync(directory, { recursive: true, force: true });
});

test('contract templates generate, record, and preserve employee PDF snapshots', async ({ page }) => {
    await signIn(page, adminEmail, adminPassword);
    const suffix = crypto.randomBytes(3).toString('hex').toUpperCase();
    const firstName = `Contract${suffix}`;
    const lastName = 'Snapshot';
    const templateName = `Contract Template ${suffix}`;
    const today = new Date().toISOString().slice(0, 10);
    const longStartDate = new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${today}T00:00:00Z`));
    const longTodayDate = new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'Africa/Kampala',
    }).format(new Date());
    const future = new Date();
    future.setFullYear(future.getFullYear() + 1);
    const endDate = future.toISOString().slice(0, 10);
    const longEndDate = new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${endDate}T00:00:00Z`));

    await page.goto('/employees/create.php');
    await page.locator('input[name="first_name"]').fill(firstName);
    await page.locator('input[name="last_name"]').fill(lastName);
    await page.locator('select[name="gender"]').selectOption('OTHER');
    await page.locator('select[name="department_id"]').selectOption({ label: 'Test Department' });
    await page.locator('select[name="position_id"]').selectOption({ label: 'Test Analyst' });
    await page.locator('input[name="employment_date"]').fill(today);
    await page.locator('select[name="contract_type"]').selectOption('PERMANENT');
    await page.locator('input[name="contract_start_date"]').fill(today);
    await page.locator('input[name="basic_salary"]').fill('1250000');
    await page.getByRole('button', { name: /Save Employee/ }).click();
    await expect(page).toHaveURL(/\/employees\/profile\.php\?id=\d+/);
    const employeeId = new URL(page.url()).searchParams.get('id');
    const employeeNumber = (await page.locator('body').textContent()).match(/NHL-\d+/)[0];

    const placeholders = [
        'company_name', 'company_address', 'company_phone', 'company_email', 'company_tin',
        'employee_name', 'employee_number', 'position', 'position_code', 'department',
        'grade', 'grade_min', 'grade_max', 'contract_type', 'start_date', 'end_date',
        'salary_amount', 'salary_words', 'today_date', 'signed_by',
    ];
    const contractBody = placeholders.map((key) => `${key}: {{${key}}}`).join('\n');
    await page.goto('/employment/contract-templates.php');
    await page.locator('input[name="name"]').fill(templateName);
    await page.locator('input[name="description"]').fill('Browser test contract');
    await page.locator('textarea[name="body"]').fill(contractBody);
    await page.getByRole('button', { name: 'Create Template' }).click();
    await expect(page.getByRole('alert')).toContainText('created.');

    await page.goto(`/employment/contract-generate.php?employee_id=${employeeId}`);
    const generatorForm = page.locator('form[method="post"]').first();
    await generatorForm.locator('select[name="template_id"]').selectOption({ label: templateName });
    await generatorForm.getByRole('button', { name: 'Generate Preview' }).click();
    const preview = page.locator('.border.rounded.p-4.bg-white');
    await expect(preview).toContainText(firstName);
    await expect(preview).toContainText(employeeNumber);
    await expect(preview).toContainText('NHL Test Company');
    await expect(preview).toContainText('Test Analyst');
    await expect(preview).toContainText('TST-ANALYST');
    await expect(preview).toContainText('Test Department');
    await expect(preview).toContainText('Test Grade');
    await expect(preview).toContainText('500,000 UGX');
    await expect(preview).toContainText('2,000,000 UGX');
    await expect(preview).toContainText('No end date');
    await expect(preview).toContainText(`start_date: ${longStartDate}`);
    await expect(preview).toContainText(`today_date: ${longTodayDate}`);
    await expect(preview).toContainText('salary_amount: 1,250,000 UGX');
    await expect(preview).toContainText('Uganda Shillings One Million Two Hundred Fifty Thousand Only');
    await expect(preview).toContainText('signed_by: Test Administrator');
    await expect(preview).not.toContainText('{{');

    await generatorForm.locator('select[name="contract_type"]').selectOption('CONTRACT');
    await generatorForm.locator('input[name="end_date"]').fill(endDate);
    await generatorForm.getByRole('button', { name: 'Generate Preview' }).click();
    await expect(page.locator('.border.rounded.p-4.bg-white')).toContainText(longEndDate);

    await generatorForm.locator('select[name="contract_type"]').selectOption('PERMANENT');
    await generatorForm.locator('input[name="end_date"]').fill('');
    await generatorForm.getByRole('button', { name: 'Generate Preview' }).click();
    await page.evaluate(() => {
        window.__contractPrintCalled = false;
        window.print = () => { window.__contractPrintCalled = true; };
    });
    await page.getByRole('button', { name: 'Print' }).click();
    expect(await page.evaluate(() => window.__contractPrintCalled)).toBe(true);
    const previewDownload = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Download as PDF' }).click();
    const previewPdf = await previewDownload;
    expect(fs.readFileSync(await previewPdf.path()).subarray(0, 5).toString()).toBe('%PDF-');

    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Record Contract' }).click();
    await expect(page).toHaveURL(/\/employment\/contracts\.php/);
    await expect(page.getByRole('alert')).toContainText('Contract PDF saved');
    let contractRow = page.getByRole('row').filter({ hasText: employeeNumber });
    const viewHref = await contractRow.getByRole('link', { name: 'View contract PDF' }).getAttribute('href');
    const viewResponse = await page.request.get(new URL(viewHref, page.url()).toString());
    expect(viewResponse.status()).toBe(200);
    expect(viewResponse.headers()['content-type']).toContain('application/pdf');
    expect(viewResponse.headers()['content-disposition']).toContain('inline');
    const savedPdfDownload = page.waitForEvent('download');
    await contractRow.getByRole('link', { name: 'Download contract' }).click();
    const savedPdf = await savedPdfDownload;
    const originalPdfHash = crypto.createHash('sha256').update(fs.readFileSync(await savedPdf.path())).digest('hex');
    expect(fs.readFileSync(await savedPdf.path()).subarray(0, 5).toString()).toBe('%PDF-');

    await page.goto('/employment/contract-templates.php');
    const templateRow = page.getByRole('row').filter({ hasText: templateName });
    await templateRow.locator('a[title="Edit"]').click();
    await page.locator('textarea[name="body"]').fill('Updated template text.');
    await page.getByRole('button', { name: 'Save Changes' }).click();
    await expect(page.getByRole('alert')).toContainText('updated.');

    await page.goto(`/employees/edit.php?id=${employeeId}`);
    await page.locator('input[name="basic_salary"]').fill('1500000');
    await page.getByRole('button', { name: 'Save Changes' }).click();
    await expect(page).toHaveURL(new RegExp(`/employees/profile\\.php\\?id=${employeeId}`));

    await page.goto('/employment/contracts.php');
    contractRow = page.getByRole('row').filter({ hasText: employeeNumber });
    const unchangedPdfDownload = page.waitForEvent('download');
    await contractRow.getByRole('link', { name: 'Download contract' }).click();
    const unchangedPdf = await unchangedPdfDownload;
    const unchangedPdfHash = crypto.createHash('sha256').update(fs.readFileSync(await unchangedPdf.path())).digest('hex');
    expect(unchangedPdfHash).toBe(originalPdfHash);

    await page.goto(`/employees/profile.php?id=${employeeId}`);
    await page.getByRole('tab', { name: 'Contracts' }).click();
    await expect(page.locator('#contracts-pane')).toHaveClass(/active show/);
    await expect(page.getByText('Contract History')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Download contract' })).toBeVisible();
});
