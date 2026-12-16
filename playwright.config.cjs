const { defineConfig } = require('@playwright/test');

const testDatabase = process.env.NHL_TEST_DB_NAME || 'nhl_hr_test';
if (!/^[a-z0-9_]+_test$/i.test(testDatabase)) {
    throw new Error('Playwright requires NHL_TEST_DB_NAME to end in _test.');
}

const phpBinary = process.env.PHP_BINARY || 'php';
const phpCommand = `"${phpBinary.replace(/"/g, '\\"')}"`;
const baseURL = 'http://127.0.0.1:8787';

module.exports = defineConfig({
    testDir: './tests/E2E',
    fullyParallel: false,
    workers: 1,
    reporter: 'list',
    use: {
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    webServer: {
        command: `${phpCommand} -S 127.0.0.1:8787 -t public`,
        url: baseURL,
        env: {
            ...process.env,
            APP_ENV: 'test',
            NHL_DB_NAME: testDatabase,
        },
        reuseExistingServer: false,
        stdout: 'ignore',
        stderr: 'pipe',
        timeout: 30000,
    },
});
