import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const source = await readFile(new URL('../../../CFWorker/FPC-worker.js', import.meta.url), 'utf8')
    + '\n//# sourceURL=CFWorker/FPC-worker.js\n';
// Load the Worker ES module without adding package.json to the Magento module.
const { default: worker } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);

const noCacheOptions = { cache: 'no-store' };
const sessionCookies = [
    'PHPSESSID=customer-session; Path=/; HttpOnly; Secure; SameSite=Lax',
    'private_content_version=12345; Path=/; Secure; SameSite=Lax',
];
const context = {
    waitUntil() {
        assert.fail('Unexpected background cache write');
    },
};

globalThis.caches = {
    default: {
        async match() {
            assert.fail('Unexpected cache lookup');
        },
        async put() {
            assert.fail('Unexpected cache write');
        },
    },
};

function sessionResponse(status = 200) {
    const headers = new Headers({
        'Cache-Control': 'private, no-store, no-cache, must-revalidate, max-age=0',
        'cf-cache-status': 'BYPASS',
    });
    for (const cookie of sessionCookies) {
        headers.append('Set-Cookie', cookie);
    }
    if (status === 302) {
        headers.set('Location', '/customer/account/index/');
    }
    return new Response('origin response', { status, headers });
}

const dynamicRequests = [
    { path: '/loginascustomer/login/index/?secret=test-secret&utm_source=test' },
    { path: '/en/loginascustomer/login/index/?secret=test-secret' },
    { path: '/LoginAsCustomer/login/index/?secret=test-secret' },
    { path: '/wishlist' },
    { path: '/wishlist?utm_source=test' },
    { path: '/wishlist/index/index/' },
    { path: '/index.php/en/wishlist/' },
    { path: '/page_cache/block/render/?blocks=cart&version=12345' },
    { path: '/shop/en/page_cache/block/render?version=12345' },
    { path: '/soap/default?wsdl&services=catalogProductRepositoryV1' },
    { path: '/index.php/soap/default?wsdl' },
    { path: '/sitemap.xml' },
    { path: '/sitemap.xml?version=2', method: 'HEAD' },
    { path: '/en/legacy/private-data/', env: { BYPASS_PATHS: '/legacy/private' } },
    { path: '/customer/section/load/?sections=loggedAsCustomer' },
    { path: '/customer/account/index/', method: 'HEAD' },
    { path: '/checkout/cart/' },
    { path: '/en/checkout/cart/' },
    { path: '/index.php/rest/V1/example' },
    { path: '/index.php/customer/account/login/' },
    { path: '/index.php/catalogsearch/result/?q=shirt' },
    { path: '/Customer?query=test' },
    { path: '/graphql', method: 'POST' },
    { path: '/catalogsearch/result/?q=food' },
    { path: '/health_check.php' },
    { path: '/pub/health_check.php' },
    { path: '/rest/V1/example', env: { BYPASS_PATHS: '/rest' } },
    { path: '/graphql?query=example', headers: { Authorization: 'Bearer test-token' } },
];

for (const { path, method = 'GET', env = {}, headers = {} } of dynamicRequests) {
    test(`${method} ${path} bypasses cache and preserves session cookies`, async (t) => {
        const request = new Request(`https://example.com${path}`, {
            method,
            redirect: 'manual',
            headers: { Cookie: 'PHPSESSID=guest-session', ...headers },
        });
        const fetchMock = t.mock.method(globalThis, 'fetch', async (incoming, options) => {
            assert.ok(incoming === request, 'Pass must forward the original Request');
            assert.deepEqual(options, noCacheOptions);
            return sessionResponse();
        });

        const response = await worker.fetch(request, { DEBUG: 'true', ...env }, context);

        assert.equal(fetchMock.mock.callCount(), 1);
        assert.equal(response.status, 200);
        assert.deepEqual(response.headers.getSetCookie(), sessionCookies);
        assert.equal(response.headers.get('X-FPC-Reason'), 'pass');
        assert.equal(response.headers.get('CF-Cache-Status'), 'BYPASS');
    });
}

for (const status of [302, 404, 503]) {
    test(`dynamic pass disables caching and preserves cookies for status ${status}`, async (t) => {
        const fetchMock = t.mock.method(globalThis, 'fetch', async (_, options) => {
            assert.deepEqual(options, noCacheOptions);
            return sessionResponse(status);
        });

        const response = await worker.fetch(
            new Request('https://example.com/customer/section/load/'),
            {},
            context
        );

        assert.equal(fetchMock.mock.callCount(), 1);
        assert.equal(response.status, status);
        assert.deepEqual(response.headers.getSetCookie(), sessionCookies);
    });
}

test('regular customer POST login preserves the request body, redirect and cookies', async (t) => {
    const request = new Request('https://example.com/customer/account/loginPost/', {
        method: 'POST',
        redirect: 'manual',
        body: 'login[username]=test@example.com&form_key=test-form-key',
    });
    const fetchMock = t.mock.method(globalThis, 'fetch', async (incoming, options) => {
        assert.equal(incoming, request);
        assert.deepEqual(options, noCacheOptions);
        return sessionResponse(302);
    });

    const response = await worker.fetch(request, {}, context);

    assert.equal(fetchMock.mock.callCount(), 1);
    assert.equal(await request.text(), 'login[username]=test@example.com&form_key=test-form-key');
    assert.equal(response.status, 302);
    assert.equal(response.headers.get('Location'), '/customer/account/index/');
    assert.deepEqual(response.headers.getSetCookie(), sessionCookies);
});

for (const path of ['/static/frontend/styles.css', '/media/catalog/image.jpg', '/pub/static/app.js',
    '/pub/media/image.webp']) {
    test(`asset ${path} bypasses Worker caching and keeps origin Cache-Control`, async (t) => {
        const request = new Request(`https://example.com${path}`);
        const fetchMock = t.mock.method(globalThis, 'fetch', async (incoming, options) => {
            assert.equal(incoming, request);
            assert.deepEqual(options, noCacheOptions);
            return new Response('asset', {
                headers: { 'Cache-Control': 'public, max-age=3600', 'cf-cache-status': 'HIT' },
            });
        });

        const response = await worker.fetch(request, { DEBUG: 'true' }, context);

        assert.equal(fetchMock.mock.callCount(), 1);
        assert.equal(response.headers.get('Cache-Control'), 'public, max-age=3600');
        assert.equal(response.headers.get('CF-Cache-Status'), 'BYPASS');
        assert.equal(await response.text(), 'asset');
    });
}

test('HEAD static assets keep origin Cache-Control', async (t) => {
    const request = new Request('https://example.com/static/frontend/styles.css', { method: 'HEAD' });
    t.mock.method(globalThis, 'fetch', async (incoming, options) => {
        assert.equal(incoming, request);
        assert.deepEqual(options, noCacheOptions);
        return new Response(null, { headers: { 'Cache-Control': 'public, max-age=3600' } });
    });

    const response = await worker.fetch(request, {}, context);

    assert.equal(response.headers.get('Cache-Control'), 'public, max-age=3600');
});

test('POST to a static path still uses dynamic pass', async (t) => {
    const request = new Request('https://example.com/static/example', { method: 'POST' });
    t.mock.method(globalThis, 'fetch', async (incoming, options) => {
        assert.equal(incoming, request);
        assert.deepEqual(options, noCacheOptions);
        return sessionResponse();
    });

    const response = await worker.fetch(request, {}, context);

    assert.deepEqual(response.headers.getSetCookie(), sessionCookies);
});

for (const [status, cacheControl, reason] of [
    [302, 'public', 'status-302'],
    [503, 'public', 'status-503'],
    [200, 'private', 'private'],
    [200, 'no-store', 'no-store'],
    [200, 'no-cache', 'no-store'],
    [200, 'public, max-age=0', 'no-store'],
]) {
    test(`the next public response is cached immediately after ${status} ${cacheControl}`, async (t) => {
        const request = new Request('https://example.com/product.html?utm_source=test', {
            headers: { Cookie: 'PHPSESSID=guest-session; X-Magento-Vary=guest-variation' },
            redirect: 'manual',
        });
        const env = { DEBUG: 'true' };
        const stored = new Map();
        t.mock.method(caches.default, 'match', async (key) => stored.get(key.url)?.clone());
        t.mock.method(caches.default, 'put', async (key, response) => stored.set(key.url, response));
        let origin = sessionResponse(status);
        origin.headers.set('Cache-Control', cacheControl);
        const fetchMock = t.mock.method(globalThis, 'fetch', async (incoming, options) => {
            assert.deepEqual(options, noCacheOptions);
            assert.equal(incoming.url, 'https://example.com/product.html');
            assert.equal(incoming.headers.get('Cookie'), request.headers.get('Cookie'));
            assert.equal(incoming.redirect, 'manual');
            return origin;
        });

        const bypass = await worker.fetch(request, env, context);
        assert.equal(bypass.status, status);
        assert.equal(bypass.headers.get('CF-Cache-Status'), 'BYPASS');
        assert.equal(bypass.headers.get('X-FPC-Reason'), reason);
        assert.equal(bypass.headers.get('X-FPC-TTL'), '0');
        assert.deepEqual(bypass.headers.getSetCookie(), sessionCookies);
        assert.equal(stored.size, 0);

        origin = new Response('public page', { headers: { 'Cache-Control': 'public, max-age=60' } });
        const writes = [];
        const miss = await worker.fetch(request, env, { waitUntil: (write) => writes.push(write) });
        await Promise.all(writes);
        assert.equal(miss.headers.get('CF-Cache-Status'), 'MISS');
        assert.equal(miss.headers.get('X-FPC-TTL'), '60');
        const hit = await worker.fetch(request, env, context);
        assert.equal(hit.headers.get('CF-Cache-Status'), 'HIT');
        assert.equal(await hit.text(), 'public page');
        assert.equal(fetchMock.mock.callCount(), 2);
    });
}

test('GraphQL isolates stores, currencies, cache IDs and authenticated contexts', async (t) => {
    const url = 'https://example.com/graphql?query=%7BstoreConfig%7Bstore_code%7D%7D';
    const base = { Store: 'first', 'Content-Currency': 'USD', 'X-Magento-Cache-Id': 'group-1' };
    const variants = [
        base,
        { ...base, Store: 'second' },
        { ...base, 'Content-Currency': 'EUR' },
        { ...base, Authorization: 'Bearer user-a' },
        { ...base, Authorization: 'Bearer user-a', 'X-Magento-Cache-Id': 'group-2' },
    ];
    const stored = new Map();
    const env = { MAGENTO_CACHE_NAMESPACE: 'active' };
    t.mock.method(caches.default, 'match', async (key) => stored.get(key.url)?.clone());
    t.mock.method(caches.default, 'put', async (key, response) => stored.set(key.url, response));
    const origin = t.mock.method(globalThis, 'fetch', async (request) => new Response(String(stored.size), {
        headers: {
            'Cache-Control': 'public, s-maxage=600',
            'X-SR-Cloudflare-FPC': '1',
            'X-Magento-Cache-Id': request.headers.get('X-Magento-Cache-Id'),
        },
    }));

    for (const status of ['MISS', 'HIT']) {
        for (const [index, headers] of variants.entries()) {
            const writes = [];
            const response = await worker.fetch(new Request(url, { headers }), env, {
                waitUntil: (write) => writes.push(write),
            });
            await Promise.all(writes);
            assert.equal(response.headers.get('CF-Cache-Status'), status);
            assert.equal(await response.text(), String(index));
        }
    }
    const sameGroup = new Request(url, { headers: { ...base, Authorization: 'Bearer user-b' } });
    const shared = await worker.fetch(sameGroup, env, context);
    assert.equal(shared.headers.get('CF-Cache-Status'), 'HIT');
    assert.equal(await shared.text(), '3');
    assert.equal(origin.mock.callCount(), variants.length);
});

test('a cacheable HEAD miss strips all cookies without populating the GET cache', async (t) => {
    t.mock.method(caches.default, 'match', async () => undefined);
    const origin = sessionResponse();
    origin.headers.set('Cache-Control', 'public, s-maxage=600');
    t.mock.method(globalThis, 'fetch', async () => origin);

    const request = new Request('https://example.com/product.html', { method: 'HEAD' });
    const response = await worker.fetch(request, {}, context);

    assert.equal(response.headers.get('CF-Cache-Status'), 'MISS');
    assert.deepEqual(response.headers.getSetCookie(), []);
    assert.equal(response.body, null);
});

for (const vary of ['X-Magento-Vary=new; Path=/', 'X-Magento-Vary=; Max-Age=0; Path=/']) {
    test(`a public response with ${vary} still delivers the context change and session cookies`, async (t) => {
        t.mock.method(caches.default, 'match', async () => undefined);
        const origin = sessionResponse();
        origin.headers.set('Cache-Control', 'public, s-maxage=600');
        origin.headers.append('Set-Cookie', vary);
        t.mock.method(globalThis, 'fetch', async () => origin);

        const request = new Request('https://example.com/', { headers: { Cookie: 'X-Magento-Vary=old' } });
        const response = await worker.fetch(request, { DEBUG: 'true' }, context);

        assert.equal(response.headers.get('X-FPC-Reason'), 'transitional-vary');
        assert.deepEqual(response.headers.getSetCookie(), [...sessionCookies, vary]);
    });
}

test('gad_campaignid shares the organic cache key and leaves storefront filters intact', async (t) => {
    const url = 'https://example.com/category/?color=blue&xgad_campaignid=keep';
    const campaign = new Request(url + '&gad_campaignid=123&gad_campaignid=456');
    const stored = new Map();
    t.mock.method(caches.default, 'match', async (key) => stored.get(key.url)?.clone());
    t.mock.method(caches.default, 'put', async (key, response) => stored.set(key.url, response));
    const origin = t.mock.method(globalThis, 'fetch', async (incoming) => {
        assert.equal(incoming.url, url);
        return new Response('category', { headers: { 'Cache-Control': 'public, max-age=60' } });
    });

    const writes = [];
    const first = await worker.fetch(campaign, {}, { waitUntil: (write) => writes.push(write) });
    await Promise.all(writes);
    assert.equal(first.headers.get('CF-Cache-Status'), 'MISS');

    const organic = await worker.fetch(new Request(url), {}, context);
    assert.equal(organic.headers.get('CF-Cache-Status'), 'HIT');
    assert.equal(origin.mock.callCount(), 1);
});

test('a cached 204 from an older deployment is ignored and replaced with the page', async (t) => {
    const request = new Request('https://example.com/product.html');
    let stored = new Response(null, { status: 204 });
    t.mock.method(caches.default, 'match', async () => stored.clone());
    t.mock.method(caches.default, 'put', async (_, response) => {
        stored = response;
    });
    t.mock.method(globalThis, 'fetch', async () => new Response('restored page'));

    const writes = [];
    const response = await worker.fetch(request, {}, { waitUntil: (write) => writes.push(write) });
    await Promise.all(writes);
    assert.equal(response.status, 200);
    assert.equal(response.headers.get('CF-Cache-Status'), 'MISS');
    assert.equal(await stored.text(), 'restored page');
});

function notFoundPage(headers = {}) {
    return new Response('not found', {
        status: 404,
        headers: {
            'Content-Type': 'text/html; charset=UTF-8',
            'Cache-Control': 'public, max-age=0, s-maxage=600',
            'X-Magento-Tags': 'cms_p_1,cat_p_42',
            'Set-Cookie': sessionCookies[0],
            ...headers,
        },
    });
}

test('a cached 404 is still a valid page hit', async (t) => {
    t.mock.method(caches.default, 'match', async () => notFoundPage());
    t.mock.method(globalThis, 'fetch', async () => assert.fail('Unexpected origin request'));

    const response = await worker.fetch(new Request('https://example.com/missing.html'), {}, context);

    assert.equal(response.status, 404);
    assert.equal(response.headers.get('CF-Cache-Status'), 'HIT');
    assert.deepEqual(response.headers.getSetCookie(), []);
    assert.equal(await response.text(), 'not found');
});

test('public 404s share the global TTL, normalized key and product purge tags', async (t) => {
    const stored = new Map();
    const env = { DEFAULT_TTL: '600', DEBUG: 'true', CACHE_404: 'true' };
    const url = 'https://example.com/product.html';
    const fetchMock = t.mock.method(globalThis, 'fetch', async () => notFoundPage());
    t.mock.method(caches.default, 'match', async (key) => stored.get(key.url)?.clone());
    t.mock.method(caches.default, 'put', async (key, response) => stored.set(key.url, response));
    const writes = [];
    const cold = await worker.fetch(new Request(url), env, { waitUntil: (write) => writes.push(write) });
    await Promise.all(writes);
    assert.equal(cold.status, 404);
    assert.equal(cold.headers.get('X-FPC-Cache-Status'), 'MISS');
    assert.equal(cold.headers.get('X-FPC-TTL'), '600');
    assert.deepEqual(cold.headers.getSetCookie(), []);
    const [page] = stored.values();
    assert.equal(page.headers.get('Cache-Control'), 'public, s-maxage=600');
    assert.equal(page.headers.get('Cache-Tag'), 'example_com,cms_p_1,cat_p_42');
    assert.deepEqual(page.headers.getSetCookie(), []);
    const hot = await worker.fetch(new Request(url + '?gclid=test'), env, context);
    assert.equal(hot.status, 404);
    assert.equal(hot.headers.get('X-FPC-Cache-Status'), 'HIT');
    assert.deepEqual(hot.headers.getSetCookie(), []);
    assert.equal(await hot.text(), 'not found');
    assert.equal(fetchMock.mock.callCount(), 1);
});

for (const [label, env, requestHeaders, path] of [
    ['disabled', { CACHE_404: 'false' }, {}, '/product.html'],
    ['zero global TTL', { DEFAULT_TTL: '0' }, {}, '/product.html'],
    ['authorization', {}, { Authorization: 'Bearer test' }, '/product.html'],
    ['AJAX', {}, { 'X-Requested-With': 'XMLHttpRequest' }, '/product.html'],
    ['GraphQL', {}, {}, '/graphql'],
]) {
    test('skips previously cached 404s and refuses new ones for ' + label, async (t) => {
        t.mock.method(caches.default, 'match', async () => notFoundPage());
        const origin = t.mock.method(globalThis, 'fetch', async () => notFoundPage());
        const request = new Request('https://example.com' + path, { headers: requestHeaders });
        const res = await worker.fetch(request, env, context);
        assert.equal(res.status, 404);
        assert.equal(res.headers.get('CF-Cache-Status'), 'BYPASS');
        assert.deepEqual(res.headers.getSetCookie(), [sessionCookies[0]]);
        assert.equal(origin.mock.callCount(), 1);
    });
}

for (const headers of [
    { 'Cache-Control': '' },
    { 'Cache-Control': 'private, max-age=600' },
    { 'Cache-Control': 'public, no-store', 'Surrogate-Control': 'max-age=600' },
    { 'Cache-Control': 'no-store, max-age=0' },
    { 'Content-Type': 'application/json' },
    { 'Set-Cookie': 'X-Magento-Vary=changed; Path=/' },
    { Vary: '*' },
]) {
    test('404 policy respects ' + JSON.stringify(headers), async (t) => {
        t.mock.method(caches.default, 'match', async () => undefined);
        t.mock.method(globalThis, 'fetch', async () => notFoundPage(headers));
        const res = await worker.fetch(new Request('https://example.com/missing'), {}, context);
        assert.equal(res.headers.get('CF-Cache-Status'), 'BYPASS');
    });
}

for (const path of [
    '/', '/category/', '/product.html', '/robots.txt', '/customer-service', '/checkout-guide', '/catalogsearch-tips',
    '/wishlist-guide', '/loginascustomer-info', '/page_cache/block/rendered/', '/bath/soap/', '/sitemap.html',
    '/sitemap.xml.bak', '/graphql',
]) {
    test(`${path} caches by activation and vary cookie after Magento enables Cloudflare FPC`, async (t) => {
        const stored = new Map();
        const fetchMock = t.mock.method(globalThis, 'fetch', async (incoming, options) => {
            assert.equal(incoming.url, `https://example.com${path}`);
            assert.deepEqual(options, noCacheOptions);
            const headers = new Headers({
                'Cache-Control': 'public, s-maxage=3600',
                'X-Magento-Tags': 'cat_p_1',
                ...(enabled ? { 'X-SR-Cloudflare-FPC': '1' } : {}),
            });
            for (const cookie of sessionCookies) headers.append('Set-Cookie', cookie);
            return new Response('storefront page', { headers });
        });
        const request = new Request(`https://example.com${path}?utm_source=test`, {
            headers: { Cookie: 'X-Magento-Vary=guest-variation' },
        });
        const env = { MAGENTO_CACHE_NAMESPACE: 'first-activation' };
        const cacheKey = new URL(`https://example.com${path}`);
        cacheKey.searchParams.set('__fpc', '2-first-activation');
        cacheKey.searchParams.set('__vary', 'guest-variation');
        cacheKey.searchParams.set('__ssl', '1');
        t.mock.method(caches.default, 'match', async (key) => stored.get(key.url)?.clone());
        t.mock.method(caches.default, 'put', async (key, response) => {
            assert.equal(key.url, cacheKey.toString());
            stored.set(key.url, response);
        });
        let enabled = false;

        const before = await worker.fetch(request, env, context);
        assert.equal(before.headers.get('CF-Cache-Status'), 'BYPASS');
        assert.deepEqual(before.headers.getSetCookie(), sessionCookies);
        assert.equal(stored.size, 0);

        enabled = true;
        const writes = [];
        const miss = await worker.fetch(request, env, { waitUntil: (write) => writes.push(write) });
        await Promise.all(writes);
        assert.equal(miss.headers.get('CF-Cache-Status'), 'MISS');
        assert.equal(miss.headers.get('X-SR-Cloudflare-FPC'), null);
        assert.deepEqual(miss.headers.getSetCookie(), []);
        assert.equal(stored.get(cacheKey.toString()).headers.get('Cache-Tag'), 'example_com,cat_p_1');
        assert.deepEqual(stored.get(cacheKey.toString()).headers.getSetCookie(), []);

        const hit = await worker.fetch(request, env, context);
        assert.equal(hit.headers.get('CF-Cache-Status'), 'HIT');
        assert.deepEqual(hit.headers.getSetCookie(), []);
        assert.equal(await hit.text(), 'storefront page');
        assert.equal(fetchMock.mock.callCount(), 2);

        enabled = false;
        const next = await worker.fetch(request, { MAGENTO_CACHE_NAMESPACE: 'next-activation' }, context);
        assert.equal(next.headers.get('CF-Cache-Status'), 'BYPASS');
        assert.equal(fetchMock.mock.callCount(), 3);
    });
}
