import { test, expect, tags } from '../../lib/fixtures';
import { CacheClient, CacheResponse, expectNoSetCookie, expectNotHit } from '../../lib/http';

/*
 * GraphQL: GET queries are cacheable per X-Magento-Cache-Id + Store + Content-Currency, authenticated
 * requests without a cache id are passed, and POSTs are never cached. Magento only lets Varnish store a
 * response when the request's X-Magento-Cache-Id equals the one Magento computes, so the tests first
 * learn the real id from Magento. G04 omits the id to isolate the Store header.
 */

const smoke = { tag: [tags.smoke] };
const readonly = { tag: [tags.readonly] };
const STORE_CODE_QUERY = '{storeConfig{store_code}}';
const STORE_LOCALE_QUERY = '{storeConfig{store_code,locale}}';

const graphqlUrl = (cache: CacheClient, path: string, query: string): string =>
    cache.withBuster(`${path}?query=${encodeURIComponent(query)}`);

const cacheIdFor = async (cache: CacheClient, path: string, query: string, storeCode: string): Promise<string> => {
    const probe = await cache.get(graphqlUrl(cache, path, query), { headers: { Store: storeCode } });
    expect(probe.status).toBe(200);
    expect(storeCodeIn(probe)).toBe(storeCode);
    const id = probe.headers['x-magento-cache-id'];
    expect(id, 'Magento must supply a cache ID for storeConfig').toBeTruthy();
    return id;
};

const storeCodeIn = (res: CacheResponse): string | null => {
    try {
        const parsed = JSON.parse(res.body) as { data?: { storeConfig?: { store_code?: string } } };
        return parsed.data?.storeConfig?.store_code ?? null;
    } catch {
        return null;
    }
};

test('G01 a GraphQL GET with a cache id is cached', smoke, async ({ cache, cfg, store }) => {
    const cacheId = await cacheIdFor(cache, cfg.paths.graphql, STORE_CODE_QUERY, store.code);
    const url = graphqlUrl(cache, cfg.paths.graphql, STORE_CODE_QUERY);
    const headers = { 'X-Magento-Cache-Id': cacheId, Store: store.code };
    const { cold, hot } = await cache.warm(url, { headers });

    for (const [res, status] of [[cold, 'MISS'], [hot, 'HIT']] as const) {
        expect(res.status).toBe(200);
        expect(res.headers['x-fpc-cache-status'], res.headers['x-fpc-reason']).toBe(status);
        expect(res.headers['x-magento-cache-id']).toBe(cacheId);
        expect(storeCodeIn(res)).toBe(store.code);
        expectNoSetCookie(res);
    }

    const mismatch = await cache.get(url, { headers: { ...headers, 'X-Magento-Cache-Id': '0'.repeat(64) } });
    expect(mismatch.status).toBe(200);
    expect(mismatch.headers['x-fpc-cache-status']).toBe('UNCACHEABLE');
    expect(mismatch.headers['x-fpc-reason']).toBe('graphql-cache-id-mismatch');
});

test('G02 an authenticated GraphQL GET without a cache id is passed', smoke, async ({ cache, cfg, store }) => {
    const url = graphqlUrl(cache, cfg.paths.graphql, STORE_CODE_QUERY);
    const headers = { Authorization: 'Bearer invalidtoken', Store: store.code };
    const { cold, hot } = await cache.warm(url, { headers });
    expectNotHit(cold, 'Authorization: Bearer without X-Magento-Cache-Id must be passed to the backend');
    expectNotHit(
        hot,
        'an authenticated GraphQL request was served from cache: a customer-specific result is shared across tokens'
    );
});

test('G03 a GraphQL POST is never cached', smoke, async ({ cache, cfg, store }) => {
    const options = {
        headers: { 'Content-Type': 'application/json', Store: store.code },
        data: { query: STORE_CODE_QUERY },
    };
    const first = await cache.post(cfg.paths.graphql, options);
    const second = await cache.post(cfg.paths.graphql, options);
    expectNotHit(first, 'a GraphQL POST must be passed');
    expectNotHit(second, 'a GraphQL POST was served from cache');
});

test('G04 the Store header separates GraphQL objects', readonly, async ({ cache, cfg, store }) => {
    test.skip(cfg.stores.length < 2, 'only one store configured');
    const other = cfg.stores.find((s) => s.code !== store.code) as (typeof cfg.stores)[number];

    const url = graphqlUrl(cache, cfg.paths.graphql, STORE_LOCALE_QUERY);
    for (const status of ['MISS', 'HIT']) {
        for (const code of [store.code, other.code]) {
            const res = await cache.get(url, { headers: { Store: code } });
            expect(res.status).toBe(200);
            expect(res.headers['x-fpc-cache-status'], res.headers['x-fpc-reason']).toBe(status);
            expect(storeCodeIn(res)).toBe(code);
        }
    }
});
