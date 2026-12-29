import { randomBytes } from 'node:crypto';
import { get } from 'node:https';
import { test, expect, tags, requirePage } from '../../lib/fixtures';
import { CacheResponse, expectNoSetCookie, expectNotHit } from '../../lib/http';

const worker = { tag: [tags.project] };
const storefrontPrefix = process.env.WORKER_STOREFRONT_PREFIX ?? '/index.php';

function expectWorker(res: CacheResponse, status: 'MISS' | 'HIT' | 'UNCACHEABLE') {
    expect(res.status).toBe(200);
    expect(res.headers['x-fpc-cache-status'], 'Enable Worker debug on the local test deployment').toBe(status);
}

test('CF01 public HTML sets no cookies on MISS or HIT', worker, async ({ cache, pageSet }) => {
    for (const { path } of pageSet) {
        const { cold, hot } = await cache.warm(cache.withBuster(path));
        expectWorker(cold, 'MISS');
        expectWorker(hot, 'HIT');
        expectNoSetCookie(cold);
        expectNoSetCookie(hot);
        expect(hot.body === cold.body, 'The same public document should be served').toBe(true);
    }
});

test('CF02 private_content_version stays out of shared HTML', worker, async ({ cache, pages }) => {
    const url = cache.withBuster(pages.home);
    const markers = [randomBytes(16).toString('hex'), randomBytes(16).toString('hex')];
    for (const value of [...markers, '']) {
        const res = await cache.get(url, { cookies: value ? { private_content_version: value } : {} });
        expectWorker(res, value === markers[0] ? 'MISS' : 'HIT');
        expectNoSetCookie(res);
        expect(markers.some(marker => res.body.includes(marker))).toBe(false);
    }
});

test('CF03 GraphQL POST returns the requested store twice without a cache hit', worker, async ({ cache, cfg, store }) => {
    for (let i = 0; i < 2; i++) {
        const res = await cache.post(cfg.paths.graphql, {
            headers: { Store: store.code, 'Content-Type': 'application/json' },
            data: { query: '{storeConfig{store_code}}' },
        });
        expectWorker(res, 'UNCACHEABLE');
        expect(res.headers['x-fpc-reason']).toBe('pass');
        const result = JSON.parse(res.body);
        expect(result.errors).toBeUndefined();
        expect(result.data.storeConfig.store_code).toBe(store.code);
    }
});

test('CF04 both storefront spellings keep private routes out of shared cache', worker, async ({ cache }) => {
    for (const prefix of ['', '/index.php']) {
        for (const path of ['/customer/section/load/?sections=cart', '/checkout/cart/', '/catalogsearch/result/?q=bag']) {
            const { cold, hot } = await cache.warm(prefix + path, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            for (const res of [cold, hot]) {
                expect(res.status, prefix + path).toBe(200);
                expectNotHit(res);
                if (prefix === storefrontPrefix) {
                    expect(res.headers['x-fpc-cache-status']).toBeUndefined();
                    expect(['DYNAMIC', 'BYPASS']).toContain(res.headers['cf-cache-status']);
                } else {
                    expectWorker(res, 'UNCACHEABLE');
                    expect(res.headers['x-fpc-reason']).toBe('pass');
                }
            }
        }
    }
});

test('CF05 each tracking parameter preserves the original Worker cache key', worker, async ({ cache, cfg, pages }) => {
    const url = cache.withBuster(pages.home);
    const { cold, hot } = await cache.warm(url);
    expectWorker(cold, 'MISS');
    expectWorker(hot, 'HIT');
    expect(hot.headers['x-fpc-cache-key']).toBeTruthy();
    for (const name of cfg.trackingParamsToAssert) {
        const tracked = await cache.get(cache.withQuery(url, name + '=123'));
        expect.soft(tracked.headers['x-fpc-cache-status'], name).toBe('HIT');
        expect.soft(tracked.headers['x-fpc-cache-key'] === hot.headers['x-fpc-cache-key'], name).toBe(true);
    }
});

test('CF06 bare question mark uses the same home key on the wire', worker, async ({ cache }) => {
    const { hot } = await cache.warm('/');
    expectWorker(hot, 'HIT');
    expect(hot.headers['x-fpc-cache-key']).toBeTruthy();
    // WHATWG URL clients can remove an empty query before sending it.
    const headers = await new Promise<import('node:http').IncomingHttpHeaders>((resolve, reject) => {
        const request = get(cache.baseUrl, { path: '/?', timeout: 30000 }, res => {
            res.resume();
            resolve(res.headers);
        });
        request.on('error', reject);
        request.on('timeout', () => request.destroy(new Error('GET /? timed out')));
    });
    expect(headers['x-fpc-cache-status']).toBe('HIT');
    expect(headers['x-fpc-cache-key'] === hot.headers['x-fpc-cache-key']).toBe(true);
});

test('CF07 trailing slash resolves to the same product directly or by a canonical redirect', worker, async ({ cache, pages }) => {
    const product = requirePage(pages, 'product').replace(/\/+$/, '');
    const res = await cache.get(product + '/');
    if (res.status === 200) {
        expect(res.headers['x-fpc-cache-key']).toBeTruthy();
        expect(res.headers['x-fpc-cache-key'] === (await cache.get(product)).headers['x-fpc-cache-key']).toBe(true);
        return;
    }
    expect([301, 308]).toContain(res.status);
    expectNotHit(res);
    const target = new URL(res.headers.location, cache.baseUrl);
    const canonical = storefrontPrefix + product;
    expect(target.href === cache.url(canonical), 'Redirect must reach the configured canonical product URL').toBe(true);
    const page = await cache.get(canonical);
    expect(page.status).toBe(200);
    expect(page.body).toContain('product-info-main');
});

test('CF08 robots.txt sets no cookies on MISS or HIT', worker, async ({ cache }) => {
    const { cold, hot } = await cache.warm(cache.withBuster('/robots.txt'));
    expectWorker(cold, 'MISS');
    expectWorker(hot, 'HIT');
    expectNoSetCookie(cold);
    expectNoSetCookie(hot);
    expect(hot.body).toMatch(/^user-agent:/im);
});

test('CF09 published sitemap contains XML without cookies', worker, async ({ cache }) => {
    const { cold, hot } = await cache.warm('/sitemap.xml');
    test.skip(cold.status === 404 && hot.status === 404, 'No published sitemap at /sitemap.xml');
    for (const res of [cold, hot]) {
        expect(res.status).toBe(200);
        expectNoSetCookie(res);
        expect(res.body).toMatch(/<(urlset|sitemapindex)\b/i);
    }
});
