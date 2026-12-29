import { expect, type BrowserContext, type Page } from '@playwright/test';

const required = ['PHPSESSID', 'X-Magento-Vary'];

/** Capture only the Magento cookies needed to reproduce a signed-in request. */
export async function sessionCookies(context: BrowserContext, source: string) {
    const cookies = (await context.cookies(source)).filter(c => required.includes(c.name) && c.value);
    expect(cookies.map(c => c.name).sort(), 'Login must set both session and vary cookies').toEqual(required);
    return cookies;
}

type SessionCookies = Awaited<ReturnType<typeof sessionCookies>>;

export function verifySharedCookies(header: string | null, cookies: SessionCookies): void {
    const sent = header?.split(/;\s*/) ?? [];
    for (const cookie of cookies) {
        expect(sent.includes(`${cookie.name}=${cookie.value}`), `Browser did not send the original ${cookie.name}`).toBe(true);
    }
}

/**
 * Use an isolated browser cookie jar for two unrelated tunnel hosts. The browser selects the cookies.
 * Only these exact document GETs can leave the fixture, bound to the corresponding configured origin.
 */
export async function sharedCookiePage(page: Page, source: string, target: string, cookies: SessionCookies) {
    const domain = 'storefront.test';
    const first = `https://first.${domain}/`;
    const second = `https://second.${domain}/`;
    const routes = new Map([[first, source], [second, target]]);
    await page.context().addCookies(cookies.map(c => ({ ...c, domain: '.' + domain })));
    await page.route('**/*', async route => {
        const request = route.request();
        const url = routes.get(request.url());
        if (!url || request.method() !== 'GET' || !request.isNavigationRequest()) {
            return route.abort();
        }
        const cookie = await request.headerValue('cookie');
        if (request.url() === first) verifySharedCookies(cookie, cookies);
        const response = await route.fetch({ url, headers: { cookie: cookie ?? '' }, maxRedirects: 0 });
        // Scope Magento's cookie changes to the same parent as the original cookies, including deletions.
        const headers = response.headers();
        const changes = response.headersArray().filter(h => h.name.toLowerCase() === 'set-cookie')
            .map(h => h.value.replace(/;\s*domain=[^;]*/ig, '') + '; Domain=.' + domain);
        if (changes.length) headers['set-cookie'] = changes.join('\n');
        await route.fulfill({ response, headers });
    });
    const document = await page.goto(first, { waitUntil: 'domcontentloaded' });
    expect(document?.status(), 'Source alias did not load the product').toBe(200);
    return second;
}
