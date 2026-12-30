<!-- Managed by agent: keep guidance consistent with this module's source. -->
<!-- Last updated: 2026-12-30 -->

# AGENTS.md

The closest `AGENTS.md` wins when resolving precedence. Inherit the host project's environment and command conventions.

- `studioraz/magento2-cloudflare` registers `SR_Cloudflare` under `SR\Cloudflare`. See `composer.json` and `etc/module.xml` for PHP ^8.1, Framework ^103.0, MySQL and AMQP MQ, SR Base ^1.5 and SR Gateway ^2.7.
- Magento Admin deploys one shared Worker per Cloudflare account, synchronizes selected zone routes, and switches the global FPC application. Image URL transformation is configured separately.

## Commands

Run Node checks from the module root. For Magento use the host wrapper, PHPUnit and Magento autoloader with `Test/Unit`. There are no Composer scripts or standalone Magento installation here.

| Task | Command |
|------|---------|
| Worker syntax | `node --input-type=module --check < CFWorker/FPC-worker.js` |
| Worker tests | `node --test Test/Unit/CFWorker/FPCWorkerTest.mjs` |
| Admin Worker controls | `node --check view/adminhtml/web/js/worker.js` |

Use [Playwright](Test/Playwright/README.md) on local DDEV tunnels only. Run `cd Test/Playwright && npm run test:portable` for the portable HTTP subset or `cd Test/Playwright && npm run test:worker` for CF01–CF09. Keep these checks separate from the 66 upstream IDs. Record Worker and CDN statuses separately and verify G01/G04 on both hosts. Skips give no coverage. Reuse synthetic accounts in the ignored `.env`. Keep hosts, secrets and results out of Git. Never deploy, purge or simulate outages from tests.

## File Map
- `CFWorker/FPC-worker.js` handles request normalization, Magento vary context, cacheability and diagnostics. Cache API entries are local to each data center. Magento supplies the public TTL on deployment.
- `Plugin/AddCacheTagHeader.php` propagates tags in `etc/frontend/di.xml` and `etc/graphql/di.xml`. Only GraphQL requires a public policy and resolver tags on the final response. Keep `Plugin/ClearLogoutVary.php` after PageCache on storefront logout.
- `Config/CacheConfig.php` and `etc/adminhtml/system.xml` cover FPC settings, purge configuration and hostname site tags. Read `srcloudflare/cache/debug` only from Default Config, including Gateway logger lookups. Keep it independent of Worker Debug Mode.
- `Model/Worker/RoutePlanner.php` plans apex and wildcard routes. Include the resolved Admin path in every zone. Apply storefront prefixes to customer, checkout, search, wishlist, Login as Customer and private block rendering. Keep REST, SOAP and `/sitemap.xml` at the root. Preserve literal custom routes and legacy substring matching.
- `Model/CloudflareClient.php`, the cache observers and `Plugin/AfterLocalClean.php` publish through `Model/PurgeQueue/Publisher.php` after the outer commit and successful local cleanup.
- `etc/communication.xml` and `etc/queue_*.xml` declare dedicated DB and AMQP transports. `CronConsumers` decorates only Magento's consumers runner. Keep the MySQL fallback reader independent of broker availability.
- `Model/PurgeQueue/Delivery.php` owns the session lock, scoped MySQL recovery and per-message acknowledgements. Each reader sends one request at a time. `Window` groups jobs by account, zone and type. Never acknowledge a later change from an in-flight batch.
- `Model/CloudflareApi.php` reserves capacity via `Limiter` before each HTTP call, including retries. Keep network I/O outside DB transactions and jobs in Magento MQ. `studioraz_cloudflare_purge_state` stores incomplete attempts and the `api` budget shared across zones, transports and Admin, including HTTP 429 pauses.
- Test Pro defaults (5/s, 25 tokens, 100 tags per request) in `etc/config.xml` and `CacheConfig`, the 200 ms refill and sustained traffic. Keep only the last second of all API attempts in `recent` (200/s). Only purge requests spend tokens.
- Review `etc/db_schema.xml` and `etc/db_schema_whitelist.json` together. The former queue table is removed during upgrade. Check for outstanding jobs on the previous version before upgrading.
- Exercise both transports with isolated zones and a local HTTP stub. Check rollback, fallback, lost confirmations, partial failure, quota exhaustion, process death, retry persistence and final error logging with Debug disabled.
- `Helper/CloudflareUrlFormatHelper.php` and frontend image plugins: Cloudflare image transformation URLs.

## Cache Integration Rules
- Keep lookup and storage on the same explicit Cache API key. `MAGENTO_CACHE_NAMESPACE` separates activations through `__fpc`. Managed deployments require the Magento origin readiness header before storing a response.
- Store only validated GET responses (200 or 404). Skip writes for uncacheable responses and Vary changes or deletion. Ignore old cached 204 entries. Check X-Magento-Vary before removing Set-Cookie from stored copies and cacheable MISS/HIT responses, including HEAD. Preserve cookies on pass and uncacheable responses.
- `srcloudflare/worker/enable_404_cache` defaults to Yes. `Plugin/CacheNotFoundPage.php` allows shared caching for the standard cacheable guest CMS 404 using the global public TTL. Apply `CACHE_404` to both reads and writes. Preserve Magento's product tags on 404s and verify automatic invalidation after re-enabling a product.
- Origin fetches use `cache: 'no-store'`; require compatibility date 2024-11-11 or later, or `cache_option_enabled`. Do not combine this option with `cf.cacheTtl`.
- Change the global cache application through `Model/Worker/CacheEngine.php`. Use `CacheConfig::CLOUDFLARE` (ID `888`). Other providers can use the former ID `3`. A successful write to `env.php` also updates the Magento `system` configuration hash before reinitializing configuration. Preserve the current engine until deployment and selected routes succeed.
- Build the Magento settings and comparison hash in `Model/Worker/DeploymentConfiguration.php`. In `Model/Worker/Deploy.php`, read Cloudflare observability before every upload and preserve the full block. Only a missing Worker gets the Logs and Issues defaults. Exclude observability, tokens and cache namespace from the hash. Save the hash and versions only after upload, route synchronization and cache activation succeed. Mark partial failures incomplete.
- `Plugin/Adminhtml/WorkerConfigurationNotice.php` compares effective configuration before and after a default-scope save. Keep saves local and deployment manual. `Model/Worker/ConfigurationStatus.php` compares against the last successful deployment for this account and Worker.
- Use `CacheEngine::getSummary()` for global FPC values, independent of Worker lookup failures. Show deployment details at both scopes. Only Default Config has actions. Keep Validate Credentials and its inline result below API Token. Preview zones with read-only requests. Never persist previews or authorize a deployment from them.
- Keep Worker Zones under Worker Configuration beside Worker Routes. Retain `srcloudflare/worker/*` and `srcloudflare/cache/*` paths. Start Deploy checks the saved token, selected zones and Cache Purge access before changing routes or uploading the Worker. Show redeployment hints for Worker settings, routes and zones. Append the native TTL hint only for Cloudflare CDN, preserving existing tooltips. Test separate help and checkbox targets with Use system value checked and unchecked.
- Keep sending tag purges to deselected zones while the Worker still serves their routes. Verify a zone was deleted before removing its tracking. Skip stale deliveries when consumed.
- Stored `Cache-Tag` values must preserve Magento tags and the hostname tag format from `CacheConfig::getSiteTag()` so PHP purge requests match Worker entries.
- Install bypass routes before uploading the Worker. Verify route capacity, ownership, deployed headers, login/logout context separation, cookie expiry at the origin and purge behavior. Local mocks alone do not establish Cloudflare behavior.
- **Security** — Keep Cloudflare zone and token settings out of commits, logs, and user-facing debug output.
