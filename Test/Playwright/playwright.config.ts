import { defineConfig } from '@playwright/test';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { environment, loadConfig } from './lib/config';

const cfg = loadConfig();
if (environment() !== 'local' || !cfg.stores.length || cfg.fixtures.mode === 'cli') {
    throw new Error('Use a local tunnel overlay with provided or no test accounts. See README.md.');
}
for (const store of cfg.stores) {
    const url = new URL(store.baseUrl);
    if (url.protocol !== 'https:' || url.hostname.endsWith('.invalid') || url.username || url.password) {
        throw new Error('Set each local HTTPS tunnel URL in varnish.config.json. See README.md.');
    }
}

export default defineConfig<{ storeCode: string }>({
    workers: 1,
    retries: 0,
    expect: { timeout: 10000 },
    timeout: 90000,
    preserveOutput: 'never',
    outputDir: join(process.env.WORKER_RESULTS_DIR || join(tmpdir(), 'sr-cloudflare-playwright'), 'output'),
    reporter: [['./reporter.ts']],
    use: {
        ignoreHTTPSErrors: false,
        channel: process.env.PW_CHANNEL || undefined,
        actionTimeout: 15000,
        navigationTimeout: 45000,
        trace: 'off',
        screenshot: 'off',
        video: 'off',
    },
    projects: cfg.stores.flatMap(store => [
        { name: 'request:' + store.code, testDir: './specs/request', use: { storeCode: store.code } },
        { name: 'browser:' + store.code, testDir: './specs/browser', use: { storeCode: store.code }, timeout: 180000 },
    ]),
});
