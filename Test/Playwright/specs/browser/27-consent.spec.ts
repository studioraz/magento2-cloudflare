import { BrowserContext, Page } from '@playwright/test';
import { test, expect, tags, requirePage, requireAccount, requireHook, Hooks } from '../../lib/fixtures';
import { workerDocument } from '../../lib/browser-worker';
import { installConsentFixture, checkConsent, chooseConsent } from '../../lib/consent';
import { Pages, StoreConfig, VarnishConfig } from '../../lib/config';
import { Account, accountRoles, isLoggedInViaSection, loginViaBrowser } from '../../lib/magento';

/*
 * Cookie consent.
 *
 * X-Magento-Vary is a functional cookie. A consent manager that blocks it after the visitor
 * declines optional cookies (or that removes it with "accept all") silently sends logged-in
 * customers to guest cache objects. Use real project hooks or explicitly opt into the
 * browser-only CookieConsent fixture. Both modes use the storefront login and product page.
 */

type ConsentHook = NonNullable<Hooks['declineOptionalCookies']>;

async function varyCookie(context: BrowserContext): Promise<string | null> {
    return (await context.cookies()).find((c) => c.name === 'X-Magento-Vary')?.value ?? null;
}

function resolvePagePath(pages: Pages, key: string): string | null {
    if (key.startsWith('/')) {
        return key;
    }
    return pages[key as keyof Pages] ?? null;
}

interface ConsentScenario {
    page: Page;
    context: BrowserContext;
    cfg: VarnishConfig;
    store: StoreConfig;
    pages: Pages;
    busterUrl: string;
    account: Account;
    consent: ConsentHook;
    allow: boolean;
    label: string;
    annotate: (type: string, description: string) => void;
}

/** Consent choice first, then login through the real form, then a cached product page as this customer. */
async function runConsentScenario(scenario: ConsentScenario): Promise<void> {
    const { page, context, cfg, store, pages, busterUrl, account, consent, label, annotate } = scenario;

    if (cfg.flags.consentFixture) await installConsentFixture(page, store.baseUrl);
    await page.goto(pages.home, { waitUntil: 'load' });
    await consent(page);
    // Warm the same URL as a guest to expose any accidental reuse after login.
    await workerDocument(await page.goto(busterUrl), 'MISS');
    await workerDocument(await page.reload(), 'HIT');
    const guestVary = await varyCookie(context);
    // beforeLogin is skipped on purpose: it may dismiss the consent bar and override the choice under test.
    await loginViaBrowser(page, cfg, account);
    expect(await isLoggedInViaSection(page, cfg), `login as ${account.key} failed after "${label}"`).toBe(true);

    const vary = await varyCookie(context);
    expect(Boolean(vary && vary !== guestVary), `missing customer X-Magento-Vary after "${label}"`).toBe(true);
    await workerDocument(await page.goto(busterUrl), 'MISS');
    const hit = await workerDocument(await page.reload(), 'HIT');
    const sent = await hit.request().headerValue('cookie');
    expect(sent?.split(/;\s*/).includes(`X-Magento-Vary=${vary}`), 'Missing customer vary on HIT').toBe(true);
    expect((await varyCookie(context)) === vary, 'X-Magento-Vary changed on reload').toBe(true);
    if (cfg.flags.consentFixture) {
        await checkConsent(page, scenario.allow);
        // Repeat the choice with an existing signed-in context. Expire only the test banner decision.
        await context.clearCookies({ name: 'pw_consent' });
        await workerDocument(await page.reload(), 'HIT');
        expect((await varyCookie(context)) === vary, 'Vary changed before consent renewal').toBe(true);
        await consent(page);
        expect((await varyCookie(context)) === vary, 'Renewing consent removed or replaced vary').toBe(true);
        await workerDocument(await page.reload(), 'HIT');
        await checkConsent(page, scenario.allow);
        expect((await varyCookie(context)) === vary, 'Vary changed after consent renewal').toBe(true);
    }
    expect(await isLoggedInViaSection(page, cfg), 'session lost on the cached page').toBe(true);

    const productPath = pages.product;
    const assertion = cfg.priceAssertions.find(
        (p) => (!p.store || p.store === store.code)
            && resolvePagePath(pages, p.page) === productPath
            && Boolean(p.expect[account.key])
    );
    if (assertion) {
        const locator = page.locator(assertion.selector ?? cfg.selectors.price).first();
        const price = (await locator.innerText({ timeout: 10000 })).trim();
        annotate('price', `${label}: ${account.key} sees ${price}`);
        expect(
            price,
            `HIT page after "${label}" shows the wrong price for ${account.key}: customer served the guest object`
        ).toContain(assertion.expect[account.key]);
    }
}

test.describe('cookie consent', () => {
    test('K01 declining optional cookies keeps X-Magento-Vary', { tag: [tags.fixtures] }, async (
        { page, context, cfg, store, pages, cache, hooks, accounts },
        testInfo
    ) => {
        const allow = false;
        const consent = cfg.flags.consentFixture ? (p: Page) => chooseConsent(p, allow)
            : requireHook(hooks, 'declineOptionalCookies');
        const product = requirePage(pages, 'product');
        const account = requireAccount(accountRoles(accounts, store).a, 'a logged-in customer');
        await runConsentScenario({
            page, context, cfg, store, pages, account, consent, allow,
            busterUrl: cache.withBuster(product),
            label: 'decline optional cookies',
            annotate: (type, description) => testInfo.annotations.push({ type, description }),
        });
    });

    test('K02 accepting all cookies keeps X-Magento-Vary', { tag: [tags.fixtures] }, async (
        { page, context, cfg, store, pages, cache, hooks, accounts },
        testInfo
    ) => {
        const allow = true;
        const consent = cfg.flags.consentFixture ? (p: Page) => chooseConsent(p, allow)
            : requireHook(hooks, 'acceptAllCookies');
        const product = requirePage(pages, 'product');
        const account = requireAccount(accountRoles(accounts, store).a, 'a logged-in customer');
        await runConsentScenario({
            page, context, cfg, store, pages, account, consent, allow,
            busterUrl: cache.withBuster(product),
            label: 'accept all cookies',
            annotate: (type, description) => testInfo.annotations.push({ type, description }),
        });
    });
});
