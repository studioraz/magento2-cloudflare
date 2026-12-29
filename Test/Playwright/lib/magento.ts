import { APIRequestContext, Page } from '@playwright/test';
import { StoreConfig, VarnishConfig } from './config';
import { CacheClient, CacheResponse } from './http';

export interface Account {
    key: string;
    email: string;
    password: string;
    firstname: string;
    lastname: string;
    token: string;
    groupId: number;
    websiteId: number;
    storeId?: number;
    storeCode?: string;
    attributes?: Record<string, string>;
}

function envKey(key: string): string {
    return key.toUpperCase().replace(/[^A-Z0-9]/g, '_');
}

/** Local synthetic accounts from VARNISH_ACCOUNT_<KEY>_EMAIL / _PASSWORD in provided mode. */
export function loadAccounts(config: VarnishConfig): Record<string, Account> {
    if (config.fixtures.mode !== 'provided') return {};
    const accounts: Record<string, Account> = {};
    for (const spec of config.fixtures.customers) {
        const email = process.env[`VARNISH_ACCOUNT_${envKey(spec.key)}_EMAIL`];
        const password = process.env[`VARNISH_ACCOUNT_${envKey(spec.key)}_PASSWORD`];
        if (email && password) {
            accounts[spec.key] = {
                key: spec.key,
                email,
                password,
                firstname: process.env[`VARNISH_ACCOUNT_${envKey(spec.key)}_FIRSTNAME`] ?? '',
                lastname: process.env[`VARNISH_ACCOUNT_${envKey(spec.key)}_LASTNAME`] ?? '',
                token: '',
                groupId: spec.groupId,
                websiteId: spec.websiteId ?? 1,
                storeCode: spec.storeCode,
                attributes: spec.attributes,
            };
        }
    }
    return accounts;
}

/** Accounts usable on a store: never submit credentials to a different website. */
export function accountsForStore(accounts: Record<string, Account>, store: StoreConfig): Account[] {
    const all = Object.values(accounts);
    const sameWebsite = all.filter((a) => a.websiteId === store.websiteId);
    return sameWebsite;
}

/** Two accounts in the same customer group plus one in another group, when available. */
export function accountRoles(accounts: Record<string, Account>, store: StoreConfig): { a: Account | null; b: Account | null; other: Account | null } {
    const list = accountsForStore(accounts, store);
    const byGroup = new Map<number, Account[]>();
    for (const account of list) {
        byGroup.set(account.groupId, [...(byGroup.get(account.groupId) ?? []), account]);
    }
    const pair = [...byGroup.values()].find((group) => group.length >= 2);
    const a = pair?.[0] ?? list[0] ?? null;
    const b = pair?.[1] ?? null;
    const other = list.find((acc) => a && acc.groupId !== a.groupId) ?? null;
    return { a, b, other };
}

/** Strings that must never show up in a shared cache object. */
export function piiMarkers(config: VarnishConfig, accounts: Record<string, Account>): string[] {
    const markers = new Set<string>(config.pii.extraMarkers);
    if (config.pii.fromFixtures) {
        for (const account of Object.values(accounts)) {
            for (const value of [account.email, account.firstname, account.lastname, account.token]) {
                if (value) {
                    markers.add(value);
                }
            }
            for (const value of Object.values(account.attributes ?? {})) {
                if (value && value.length >= 6 && !/^(approved|pending|1|0)$/.test(value)) {
                    markers.add(value);
                }
            }
        }
    }
    return [...markers];
}

export interface RequestSession {
    context: APIRequestContext;
    response: CacheResponse;
    cookies: Array<{ name: string; value: string; domain: string; path: string; httpOnly: boolean; secure: boolean; sameSite: string }>;
    cookieHeader: string;
    varyCookie: string | null;
}

function randomFormKey(): string {
    return Math.random().toString(36).slice(2, 10) + Math.random().toString(36).slice(2, 10);
}

/**
 * Logs in without a browser: GET the login page for a session and form key, then POST loginPost.
 * The returned context carries the session cookies for follow-up requests.
 */
export async function loginViaRequest(client: CacheClient, config: VarnishConfig, account: Account): Promise<RequestSession> {
    const context = await client.newContext();
    const loginPage = await client.get(config.paths.loginPage, { context, maxRedirects: 2 });

    let formKey = (await context.storageState()).cookies.find((c) => c.name === 'form_key')?.value;
    if (!formKey) {
        const match = loginPage.body.match(/name=["']form_key["'][^>]*value=["']([^"']+)["']/);
        formKey = match?.[1];
    }
    if (!formKey) {
        formKey = randomFormKey();
    }

    const response = await client.post(config.paths.loginPost, {
        context,
        cookies: { form_key: formKey },
        form: {
            form_key: formKey,
            'login[username]': account.email,
            'login[password]': account.password,
            send: '',
        },
        maxRedirects: 0,
    });

    const cookies = (await context.storageState()).cookies as RequestSession['cookies'];
    return {
        context,
        response,
        cookies,
        cookieHeader: cookies.map((c) => `${c.name}=${c.value}`).join('; '),
        varyCookie: cookies.find((c) => c.name === 'X-Magento-Vary')?.value ?? null,
    };
}

/**
 * Logs in through the real login form. When hooks are passed, `beforeLogin` runs on the loaded
 * login page (for example to dismiss a consent overlay that would block the submit button).
 */
export async function loginViaBrowser(
    page: Page,
    config: VarnishConfig,
    account: Account,
    hooks: { beforeLogin?(page: Page): Promise<void> } = {}
): Promise<void> {
    await page.goto(config.paths.loginPage, { waitUntil: 'domcontentloaded' });
    if (hooks.beforeLogin) {
        await hooks.beforeLogin(page);
    }
    const email = page.locator(config.selectors.loginEmail).filter({ visible: true }).first();
    await email.fill(account.email);
    await page.locator(config.selectors.loginPassword).filter({ visible: true }).first().fill(account.password);

    // Themes often render a second, hidden login form (header, mobile). Submit the form that holds the visible
    // email field; fall back to the configured selector, visible matches only.
    const form = email.locator('xpath=ancestor::form[1]');
    const inForm = form.locator("button[type='submit'], input[type='submit']").filter({ visible: true });
    const submit = (await inForm.count()) > 0
        ? inForm.first()
        : page.locator(config.selectors.loginSubmit).filter({ visible: true }).first();

    await Promise.all([
        page.waitForURL((url) => !url.pathname.includes('/customer/account/login'), { timeout: 30000 }),
        submit.click(),
    ]);
}

export async function isLoggedInViaSection(page: Page, config: VarnishConfig): Promise<boolean> {
    const response = await page.request.get(`${config.paths.sectionLoad}?sections=customer&force_new_section_timestamp=true`, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!response.ok()) {
        return false;
    }
    const data = (await response.json()) as { customer?: { firstname?: string } };
    return Boolean(data.customer?.firstname);
}
