# Magento cache checks with Playwright

Use this standalone test package against a **local Magento installation exposed through its test tunnel**. It has no deploy, purge or customer provisioning commands. The tests warm cache entries and make real requests. The browser suite can sign in, sign out and add a product to a guest cart. Use dedicated synthetic accounts only.

## Choose a run

| Command | Scope per configured store | Browser required |
| --- | --- | --- |
| `npm run test:portable` | 33 HTTP scenarios for Magento cache behavior | No |
| `npm run test:worker` | 9 Cloudflare Worker checks (CF01–CF09) | No |
| `npm run test:request` | 54 HTTP cases (45 adapted cases and 9 Worker checks) | No |
| `npm run test:browser` | All 21 cases from the browser directory | Yes for UI flows |
| `npm test -- --grep-invert 'CF0[1-9] '` | 66 adapted Varnish Extended cases | Yes |
| `npm test` | All 75 cases | Yes |

The portable subset includes 31 scenarios from `specs/request` plus L06 (login POST sets the vary cookie) and W03 (store query parameter). Those two tests live under `specs/browser` upstream but use only HTTP fixtures. The commands overlap. Count each scenario ID once in the summary across storefronts. Show individual storefront results when they differ.

## First run

1. From the Magento root, start the local project if necessary. Check the two website base URLs, store codes, FPC engine, Worker debug headers and deployment status in Magento Admin. The shared Worker should be current for the intended test zones. This test package never triggers deployment.
2. On this DDEV project run the connector checks below. Confirm that the public test hosts point only to this DDEV origin and that Admin is isolated. The connector exposes the storefronts on the internet. Starting it does not switch the Magento cache application.
3. Use Node.js 22 or 24 and install the locked dependencies from the test directory.

```sh
ddev cf-tunnel status
ddev cf-tunnel check
ddev cf-tunnel start
cd modules/studioraz/magento2-cloudflare/Test/Playwright
npm ci
cp -n varnish.config.example.json varnish.config.json
```

Edit the ignored `varnish.config.json`. Replace both example URLs with the HTTPS tunnel origins. Set the website IDs, store view codes, currencies, Admin test path, a real category, an in-stock simple product and a CMS page. The example uses Magento sample data and Luma. An empty or missing page is skipped by cases that require it. Keep the two storefronts on distinct hosts with a common product path for M01.

Use the storefront's actual URL paths. Adjust the Luma login selector and signed-in UI marker when testing another theme.

For CF01–CF09, enable Worker debug headers on the local deployment. CF04 and CF07 use the Magento storefront prefix for bypass routes and canonical product redirects. If **Use Web Server Rewrites** is enabled, set `WORKER_STOREFRONT_PREFIX=` (empty) in the ignored `.env`. Leave the variable unset for `/index.php`.

Use only the local overlay. No Cloudflare API key, account ID, zone ID or tunnel token belongs in the test package. The CLI loads `.env` from the working directory. Setting `VARNISH_PROJECT_DIR` relocates both local files. The environment label alone cannot validate a hostname.

## Accounts and privacy

Guest scenarios work immediately. The example maps A1 and A2 to website 1 and B1 and B2 to website 2. Reuse existing test accounts or create two distinct synthetic customers in the same group per website using local Magento Admin. Use different, unique first and last names. Match the website and group IDs in the overlay. For each key supply four values in the ignored `.env` file or environment. For example, replace the placeholders for A1 and repeat for A2, B1 and B2.

```dotenv
VARNISH_ACCOUNT_A1_EMAIL=
VARNISH_ACCOUNT_A1_PASSWORD=
VARNISH_ACCOUNT_A1_FIRSTNAME=
VARNISH_ACCOUNT_A1_LASTNAME=
```

Keep the accounts and the private `.env` file between runs. Playwright loads the file automatically. After replacing the local database, verify that the accounts still exist and match their website IDs. Missing credentials cause dependent tests to skip. Each store uses only its own accounts. To force a guest run, set `VARNISH_FIXTURE_MODE=none`. P02 checks private endpoints, V01 verifies each signed-in customer's own section, and I01 searches public documents and the guest DOM for synthetic customer data.

## Running and debugging

```sh
npm run typecheck
npm run test:portable -- --list --reporter=list
npm run test:portable
npm run test:worker
npm run test:request -- --project=request:default --grep 'N03|N05|M01|G03'
npm run test:request -- --grep 'S01|S04'
```

For S01 and S04, set `flags.cache404` in the local overlay to match the deployed **Enable caching of 404 responses** setting (default `true`). S01 checks the second request to a missing page. S04 checks the same URL with a tracking parameter. The test flag only changes expectations.

S03 needs a path that returns 404 for a guest and 200 for a customer on the same website. Add a `conditionalUrls` entry for each store in the local overlay. Use an existing restricted page or a disposable local test page. The optional `expectedText` should identify the accessible content without including personal data.

```json
{
  "conditionalUrls": [
    { "store": "default", "url": "/members-only", "visibleTo": "a1", "guestStatus": 404, "expectedText": "Members" },
    { "store": "second", "url": "/members-only", "visibleTo": "b1", "guestStatus": 404, "expectedText": "Members" }
  ]
}
```

With 404 caching enabled, S03 first confirms a guest MISS and HIT, signs in to check the same URL twice and verifies that a fresh guest still receives the cached 404. Without a matching URL and account, S03 skips. Remove temporary entries when the local test page is gone.

Run `npm test -- --grep 'G0[1-4] |S03 '` with Worker debug headers enabled. G01 obtains a real cache ID from Magento, requires a MISS followed by a HIT, and rejects a mismatched ID. G04 omits the ID and changes only the Store header on the same URL. Both stores must be reachable through each host used by G04.

To check product invalidation on a disposable local storefront, use an enabled sample product with a known URL. Warm the URL twice as a guest. Disable the product in Magento and wait for indexing and the purge queue to finish. With 404 caching enabled, verify a 404 HIT with the product tag. Restore the original status even if a check fails. After the next indexing and purge cycle, verify a 200 HIT with product HTML. Keep the same URL, query string and guest context throughout. Clearing the cache manually would invalidate this check.

For browser checks use the installed Chrome with `PW_CHANNEL=chrome npm test`, or run `npx playwright install chromium` once and then `npm test`. Use `npm run test:browser -- --project=browser:default --grep 'V01|V02'` to focus on private sections and the cart. For a single test, pass its file or use `--grep` with `npm test`. The portable command already supplies its own filter.

The runner uses one worker and zero retries. A failing assertion produces a nonzero exit code. The built-in reporter prints the case ID and source location and saves a compact `results.json` in the displayed system temporary directory. Set `WORKER_RESULTS_DIR` to an absolute, private directory outside the module to keep a separate report per run. Each run replaces the report at that location. Logs from alternate Playwright reporters can include sensitive headers, URLs or browser content.

On completion return to the Magento root and run `ddev cf-tunnel stop` if you started the connector. Do not stop a connector in use by another developer.

## Currency, shared cookies and consent

Run these checks with Worker debug headers enabled. Install the locked test dependencies with `npm ci` after updating the suite. Set both fixture flags explicitly in the ignored `varnish.config.json` only when using synthetic customers and two trusted local test hosts.

```json
{
  "flags": {
    "sharedCookieFixture": true,
    "consentFixture": true
  }
}
```

Merge the flags into the existing object. Keep `autodetect` disabled. Run the tests on both storefronts with the following command.

```sh
PW_CHANNEL=chrome npm test -- --grep 'W01 |W04 |K01 |K02 '
```

- **W01** uses each store's real default `currency` and an enabled `switchCurrency` with a different exchange rate. Both stores may default to USD and offer EUR. Use a priced product with currency metadata. The test uses Luma's menu or a project `switchCurrency` hook. It checks both prices on the same URL and revisits it as a new guest.
- **W04** signs in on the source website. With `sharedCookieFixture` enabled, Playwright places only the synthetic customer's session and vary cookies on a shared parent in an isolated browser. It maps two sibling `.test` pages to the configured product URLs and forwards the browser's cookies to the respective tunnel hosts. It adjusts the domain of response cookies so the browser applies changes and deletions. The test checks the raw product HTML on the first request, including a possible `transitional-vary` response, and on the cache fill and HIT. This covers the Worker with shared cookies. It does not validate DNS, Magento's deployed cookie domain or client-side personalization. To test real siblings, disable the fixture and set `flags.cookieDomain` to their actual shared domain. The test checks that the original cookies were sent.
- **K01 and K02** use the bundled CookieConsent library only in the test browser when `consentFixture` is enabled. Rejecting optional cookies must remove a synthetic analytics cookie. Accepting all must preserve it. The choice must persist through login and reload. The test expires only the banner decision and repeats the choice after login to check that the existing vary cookie survives. The same product URL must have separate guest and customer entries. For a storefront's own consent module disable this fixture and implement `declineOptionalCookies(page)` and `acceptAllCookies(page)` in the overlay's `hooks.ts`.
- **C03** expects configured Varnish cookie bypass rules. Leave `flags.passOnCookieRegexes` empty for the Worker. **I02** requires `pii.extraMarkers` specific to a project's personalization. Use unique synthetic strings known to occur in private data. I01 covers the standard test customer markers.

## Reading results

- The HTTP adapter prefers `X-FPC-Cache-Status` and records `X-FPC-Reason`. On routes outside the Worker, it reads `CF-Cache-Status`. CDN revalidation means a cached object was reused. The report retains the original CDN status. Direct Magento Varnish responses can supply `X-Magento-Cache-Debug`. Age alone cannot identify which cache served the response. See [Cloudflare cache responses](https://developers.cloudflare.com/cache/concepts/cache-responses/).
- CF01–CF04 check cookies on public HTML, isolation of `private_content_version`, GraphQL POST and private routes. CF05–CF07 check individual tracking parameters, a bare `?` and trailing slashes on product URLs. CF08 checks that `/robots.txt` sets no cookies on MISS or HIT.
- M03 accepts HTTP 200 or 404 for `/sitemap.xml`. CF09 expects cookie-free sitemap XML on both requests and skips if both return 404.
- Unique `_vt` parameters isolate cold objects without purging. Compare the recorded Cloudflare locations before drawing conclusions about repeated HITs. Real paths without a unique parameter, especially M02, can already be warm.
- H05, B01 and M02 require cookie-free cacheable responses.
- Some upstream assertions deliberately express Varnish policy. For example, N07 expects HEAD to warm GET and R01 expects one MISS for simultaneous requests. Check the intended Worker behavior before treating a mismatch as a defect.
- The portable subset retains meaningful failures including a tracking parameter that creates a separate cache entry. It excludes engine policies such as forced 404 caching, strict handling of trailing slashes, the VCL response-header list and request coalescing. A skipped case provides no evidence for its assertion.

## Which tests travel across cache engines?

| Scenario | What to reuse |
| --- | --- |
| N01–N03, N05–N06, N08–N09, E01–E03, E05 | Cold and warm GETs, sorting, campaign parameters, unknown filters, case, port and query punctuation. The exact list of ignored parameters is a store policy. |
| H03, H06–H07, C01–C02, C04 | Allowed Vary values, safe HTML, compression, cookies and separation of Magento HTTP contexts. |
| U01–U05, P01–P02, S02–S03 | Private endpoints, POST, redirects and conditional access. Supply a real restricted URL for S03. Check for 404 responses before claiming an endpoint is functional. |
| G02–G04, M01, M03 | GraphQL pass and store identity, host separation and sitemap response. The local G04 checks Worker headers for each store. |
| L06, W03 | Login POST cookie and store selection. Both use HTTP despite the upstream folder name. |
| L01–L05, I01, V01–V02, W02, T01–T02 | Useful cross-engine UI flows. They need a browser, a theme and in some cases synthetic accounts. Run these separately from the portable subset. |

The upstream D01–D03 scenarios would need controlled catalog changes and invalidation on a dedicated test installation. D04–D08 assume purge ACLs, Varnish grace or forced refresh semantics. The local package omits the destructive project.

## Provenance

Studio Raz adapted 66 cases from [Elgentos Magento 2 Varnish Extended, commit bfdc02b](https://github.com/elgentos/magento2-varnish-extended/tree/bfdc02ba814c788f3452c8111dc4b2425c09fecf/tests/playwright). The nine Cloudflare Worker checks (CF01–CF09) live separately in [11-worker.spec.ts](specs/request/11-worker.spec.ts). The standalone test package uses the upstream [Open Software License 3.0](LICENSE.txt).

The request and browser specs preserve upstream IDs. The local runner replaces Varnish preflight, CLI fixtures and destructive projects with a local overlay, provided customers and a compact reporter. The adapter handles Cloudflare status headers. E01–E05 run without Varnish-specific expected failures. Browser contexts verify TLS and V02 waits for Luma to enable the button. W01, W04, K01 and K02 use the Worker status headers and the optional setup above. When refreshing upstream, compare the pinned files before replacing the adapter or changing expected results.
