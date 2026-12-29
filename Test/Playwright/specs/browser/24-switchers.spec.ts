import { sessionCookies, sharedCookiePage, verifySharedCookies } from '../../lib/shared-cookies';
import { workerDocument, type DocumentStatus } from '../../lib/browser-worker';
import { BrowserContext, Response } from '@playwright/test';
import { test, expect, tags, requireAccount, requirePage } from '../../lib/fixtures';
import { CacheStatus, cacheStatusOf, expectCacheStatus, expectNotHit, findPii, splitCredentials } from '../../lib/http';
import { StoreConfig, VarnishConfig, pagesFor } from '../../lib/config';
import { accountRoles, isLoggedInViaSection, loginViaBrowser } from '../../lib/magento';

/*
 * Store and currency switchers.
 *
 * A currency switch changes the X-Magento-Vary cookie, so the browser moves to another set of
 * cache objects while the objects it visited before stay untouched. Switching store by URL must
 * land on the other store (the Host header is part of the hash) without bouncing back.
 */

async function statusOf(response: Response | null): Promise<CacheStatus> {
    expect(response, 'navigation produced no document response').not.toBeNull();
    return cacheStatusOf(await (response as Response).allHeaders());
}

async function varyCookie(context: BrowserContext): Promise<string | null> {
    return (await context.cookies()).find((c) => c.name === 'X-Magento-Vary')?.value ?? null;
}

function otherStore(cfg: VarnishConfig, store: StoreConfig): StoreConfig | null {
    return cfg.stores.find((s) => s.code !== store.code) ?? null;
}

function absoluteUrl(store: StoreConfig, path: string): string {
    return new URL(path.replace(/^\//, ''), splitCredentials(store.baseUrl).baseUrl).toString();
}

test.describe('switchers', () => {
    test('W01 currency switch moves the browser to new objects, old ones untouched', { tag: [tags.readonly] }, async (
        { browser, page, context, cfg, store, pages, cache, hooks },
        testInfo
    ) => {
        test.skip(!store.currency, 'stores[].currency is not configured for this store');
        const target = store.switchCurrency ?? cfg.stores
            .find(s => s.code !== store.code && s.currency && s.currency !== store.currency)?.currency;
        test.skip(!target, 'configure stores[].switchCurrency for a second enabled currency');
        const code = target as string;
        expect(code).toMatch(/^[A-Z]{3}$/);
        expect(code).not.toBe(store.currency);

        // The same product URL must keep both variants. A different buster would hide a key collision.
        const url = cache.withBuster(requirePage(pages, 'product'));
        await workerDocument(await page.goto(url), 'MISS');
        await workerDocument(await page.reload(), 'HIT');
        const price = page.locator(cfg.selectors.price).first();
        const currency = page.locator('meta[property="product:price:currency"]');
        await expect(currency).toHaveAttribute('content', store.currency!);
        const amount = page.locator('meta[property="product:price:amount"]');
        const initialAmount = await amount.getAttribute('content');
        const priceBefore = (await price.innerText()).trim();
        expect(priceBefore).toBeTruthy();
        const initialVary = await varyCookie(context);

        // Switch elsewhere so the return redirect cannot warm the product URL.
        await page.goto(pages.home);
        if (hooks.switchCurrency) {
            await hooks.switchCurrency(page, code);
        } else if (store.switchCurrency) {
            const menu = page.locator('#switcher-currency');
            // Luma renders the link before its dropdown and delegated POST handler are ready.
            const trigger = menu.locator('.switcher-trigger');
            await expect(trigger).toHaveAttribute('aria-haspopup', 'true');
            await page.waitForFunction(() => {
                const { jQuery } = window as Window & {
                    jQuery?: (doc: Document) => { data(key: string): unknown };
                };
                return Boolean(jQuery?.(document).data('mage-dataPost'));
            });
            await trigger.click();
            const [switched] = await Promise.all([
                page.waitForResponse(r => r.url().includes('/directory/currency/switch/') &&
                    r.request().method() === 'POST'),
                menu.locator(`.currency-${code} a`).click(),
            ]);
            expect(switched.status()).toBe(302);
            await expect(trigger).toContainText(code);
        } else {
            const switched = await page.goto(cfg.paths.currencySwitch.replace('{code}', code));
            expect(switched?.request().redirectedFrom()).toBeTruthy();
        }

        const vary = await varyCookie(context);
        expect(Boolean(vary && vary !== initialVary), 'currency switch must change X-Magento-Vary').toBe(true);
        await workerDocument(await page.goto(url), 'MISS');
        await expect(currency).toHaveAttribute('content', code);
        await workerDocument(await page.reload(), 'HIT');
        await expect(currency).toHaveAttribute('content', code);
        const priceAfter = (await price.innerText()).trim();
        if (initialAmount) {
            const converted = Number(await amount.getAttribute('content'));
            expect(converted, 'Converted amount must be positive for the selected test product').toBeGreaterThan(0);
            expect(converted, 'Price changed symbol only').not.toBe(Number(initialAmount));
        }
        expect(priceAfter).toBeTruthy();
        expect(priceAfter).not.toBe(priceBefore);
        testInfo.annotations.push({ type: 'price', description: `before=${priceBefore} after=${priceAfter}` });

        // A new guest must still see the original cached price.
        const guest = await browser.newPage({ baseURL: store.baseUrl });
        try {
            await workerDocument(await guest.goto(url), 'HIT');
            await expect(guest.locator('meta[property="product:price:currency"]')).toHaveAttribute('content', store.currency!);
            await expect(guest.locator(cfg.selectors.price).first()).toHaveText(priceBefore);
        } finally {
            await guest.close();
        }
    });

    test('W02 another store can be opened directly without bouncing back', { tag: [tags.readonly] }, async (
        { page, cfg, store, cache },
        testInfo
    ) => {
        const other = otherStore(cfg, store);
        test.skip(!other, 'only one store configured');
        const otherPages = pagesFor(cfg, other as StoreConfig);
        const url = absoluteUrl(other as StoreConfig, cache.withBuster(otherPages.product ?? otherPages.home));
        const expectedHost = new URL(splitCredentials((other as StoreConfig).baseUrl).baseUrl).host;

        const first = await page.goto(url);
        expect(first, 'no document response from the other store').not.toBeNull();
        expect((first as Response).status(), `other store ${url} did not answer 200`).toBe(200);
        expect(
            new URL(page.url()).host,
            `browser was bounced from ${expectedHost} to ${new URL(page.url()).host}: store cookie or website redirect`
        ).toBe(expectedHost);
        testInfo.annotations.push({ type: 'cache', description: `first: ${await statusOf(first)}` });

        const second = await statusOf(await page.reload());
        expect(['HIT', 'HIT-GRACE'], `second load on the other store is ${second}: page not cached there`)
            .toContain(second);
    });

    test('W03 ___store parameter creates a separate object', { tag: [tags.edge] }, async (
        { cfg, store, pages, cache },
        testInfo
    ) => {
        const other = otherStore(cfg, store);
        test.skip(!other, 'only one store configured');
        const path = pages.product ?? pages.home;
        const buster = cache.buster();
        const plainUrl = cache.withBuster(path, buster);

        const withStore = await cache.get(cache.withQuery(plainUrl, `___store=${(other as StoreConfig).code}`));
        testInfo.annotations.push({
            type: 'cache',
            description: `___store request: ${withStore.status} ${withStore.cacheStatus}`,
        });
        expectNotHit(withStore, 'the ___store request was served from an existing object');

        const plain = await cache.get(plainUrl);
        expectCacheStatus(plain, 'MISS', 'the plain URL was warmed by the ___store request: must be separate objects');
    });

    test('W04 shared cookie domain does not leak customer data into another store', { tag: [tags.fixtures] }, async (
        { browser, page, context, cfg, store, cache, hooks, accounts }
    ) => {
        const { cookieDomain, sharedCookieFixture } = cfg.flags;
        test.skip(!cookieDomain && !sharedCookieFixture, 'set flags.cookieDomain or enable the shared cookie fixture');
        expect(sharedCookieFixture && Boolean(cookieDomain), 'Choose real shared cookies or aliases, not both').toBe(false);
        const other = otherStore(cfg, store);
        if (!other) return test.skip(true, 'only one store configured');
        const a = requireAccount(accountRoles(accounts, store).a, 'a logged-in customer');
        await loginViaBrowser(page, cfg, a, hooks);
        expect(await isLoggedInViaSection(page, cfg), `login as ${a.key} failed`).toBe(true);

        const query = cache.buster();
        const source = absoluteUrl(store, cache.withBuster(requirePage(pagesFor(cfg, store), 'product'), query));
        const otherPages = pagesFor(cfg, other);
        const target = absoluteUrl(other, cache.withBuster(requirePage(otherPages, 'product'), query));
        expect(new URL(source).origin).toBe(new URL(store.baseUrl).origin);
        expect(new URL(target).origin).toBe(new URL(other.baseUrl).origin);
        expect(new URL(target).hostname).not.toBe(new URL(source).hostname);
        const cookies = await sessionCookies(context, source);
        const markers = [a.email, a.firstname, a.lastname, a.token].filter(value => value.length >= 4);
        expect(markers.length, 'W04 needs distinct customer markers').toBeGreaterThan(0);
        const visitor = sharedCookieFixture ? await browser.newPage({ javaScriptEnabled: false }) : page;
        try {
            const url = sharedCookieFixture ? await sharedCookiePage(visitor, source, target, cookies) : target;
            const visit = async (expected: DocumentStatus) => {
                const doc = await workerDocument(await visitor.goto(url, { waitUntil: 'domcontentloaded' }), expected);
                const hits = findPii(await doc.text(), markers, cfg.pii.checkEncodings);
                expect(hits.length, 'Source customer data in shared product HTML').toBe(0);
                return doc;
            };
            const first = await visit('MISS_OR_TRANSITION');
            verifySharedCookies(await first.request().headerValue('cookie'), cookies);
            if (await first.headerValue('x-fpc-cache-status') === 'UNCACHEABLE') {
                const original = cookies.find(c => c.name === 'X-Magento-Vary')!;
                const changed = (await visitor.context().cookies(url)).every(c =>
                    c.name !== original.name || c.value !== original.value);
                expect(changed, 'Browser retained the previous vary after the transition').toBe(true);
                await visit('MISS');
            }
            await visit('HIT');
        } finally {
            if (sharedCookieFixture) await visitor.close();
        }
    });
});
