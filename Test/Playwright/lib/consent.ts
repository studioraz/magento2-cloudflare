import { expect, type Page } from '@playwright/test';
import type CookieConsent from 'vanilla-cookieconsent';

declare global {
    interface Window { CookieConsent: typeof CookieConsent }
}

// Only installed in this Playwright page. Never change the storefront or the Worker response.
export async function installConsentFixture(page: Page, baseUrl: string): Promise<void> {
    await page.addInitScript({ path: require.resolve('vanilla-cookieconsent') });
    await page.addInitScript(origin => {
        if (window !== window.top || location.origin !== origin) return;
        document.addEventListener('DOMContentLoaded', () => {
            void window.CookieConsent.run({
                hideFromBots: false,
                cookie: { name: 'pw_consent' },
                categories: {
                    necessary: { enabled: true, readOnly: true },
                    analytics: { autoClear: { cookies: [{ name: 'pw_analytics' }] } },
                },
                language: {
                    default: 'en',
                    translations: {
                        en: {
                            consentModal: {
                                title: 'Cookie preferences',
                                description: 'Allow optional analytics cookies?',
                                acceptAllBtn: 'Accept all cookies',
                                acceptNecessaryBtn: 'Decline optional cookies',
                            },
                            preferencesModal: { sections: [] },
                        },
                    },
                },
            });
        });
    }, new URL(baseUrl).origin);
}

export async function checkConsent(page: Page, allow: boolean): Promise<void> {
    await expect.poll(() => page.evaluate(() => ({
        saved: window.CookieConsent.validConsent(),
        necessary: window.CookieConsent.acceptedCategory('necessary'),
        analytics: window.CookieConsent.acceptedCategory('analytics'),
        marker: window.CookieConsent.validCookie('pw_analytics'),
    }))).toEqual({ saved: true, necessary: true, analytics: allow, marker: allow });
}

export async function chooseConsent(page: Page, allow: boolean): Promise<void> {
    await page.addStyleTag({ path: require.resolve('vanilla-cookieconsent/dist/cookieconsent.css') });
    // Seed a harmless optional cookie. CookieConsent itself must clear it on refusal.
    await page.evaluate(() => { document.cookie = 'pw_analytics=1; Path=/; Secure; SameSite=Lax'; });
    expect(await page.evaluate(() => window.CookieConsent.validCookie('pw_analytics'))).toBe(true);
    const name = allow ? 'Accept all cookies' : 'Decline optional cookies';
    await page.getByRole('button', { name, exact: true }).click();
    await checkConsent(page, allow);
}
