import { defineConfig } from '@playwright/test';

const baseURL = 'http://127.0.0.1:4173';

export default defineConfig({
    testDir: './tests',
    use: {
        baseURL,
        browserName: 'chromium',
        locale: 'en-US',
    },
    webServer: {
        command: 'php -S 127.0.0.1:4173 -t ../../dist',
        url: baseURL,
    },
});
