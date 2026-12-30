# Magento 2 Cloudflare Integration

> Use Cloudflare as your Magento 2 full-page cache and image optimization CDN.

[![Latest Version](https://img.shields.io/packagist/v/studioraz/magento2-cloudflare.svg)](https://packagist.org/packages/studioraz/magento2-cloudflare)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENCE)

---

## Table of Contents

1. [Overview](#overview)
2. [Features](#features)
3. [Prerequisites](#prerequisites)
4. [Installation](#installation)
5. [Configuration](#configuration)
    - [Cloudflare Images](#cloudflare-images)
    - [Full Page Cache Settings](#cloudflare-cache)
6. [How It Works](#how-it-works)
7. [Deploying the Cloudflare Worker](#deploying-the-cloudflare-worker)
    - [Deployment Steps](#deployment-steps)
    - [Worker logs and issues](#worker-logs-and-issues)
    - [Applying saved Worker changes](#applying-saved-worker-changes)
    - [Worker Environment Variables](#worker-environment-variables)
    - [Worker Routes](#worker-routes)
8. [Automatic Cache Purging](#automatic-cache-purging)
    - [Queue setup and recovery](#queue-setup-and-recovery)
9. [Image Optimization](#image-optimization)
10. [Troubleshooting](#troubleshooting)
11. [Contributing](#contributing)
12. [License](#license)

---

## Overview

The module lets store administrators deploy and manage Cloudflare full-page caching from Magento Admin. Cloudflare serves cached storefront pages closer to shoppers, and Magento clears affected pages when store content changes. The module can also serve resized and optimized storefront images through Cloudflare.

Developed and maintained by [Studio Raz](https://studioraz.co.il/) and released as open-source for the Magento community.

---

## Features

### Full-Page Cache

- Validate API credentials and review accessible zones before saving, then deploy one Worker to the selected zones.
- Switch to Cloudflare CDN after a successful deployment and return to a configured Varnish installation after deleting the Worker.
- See which changes require a manual Worker deployment and check whether the active Worker matches the saved settings.
- Clear affected pages in the background so store staff can continue working while Cloudflare processes changes.
- Share the purge allowance across websites and retry failed purges independently for each zone.
- Automatic cleanup of 50+ marketing/tracking query parameters (UTM, Facebook, Google Ads, etc.) to improve cache hit rates
- Cache public GraphQL GET responses separately by store, currency and customer context.
- Configurable TTL, bypass routes, and debug headers
- After a temporary error or a private response, the Worker can cache the next eligible page immediately.

### Image Optimization

- Automatic image URL rewriting to Cloudflare's image resizing pipeline
- Serves images in the best format the browser supports (WebP, AVIF, or original)
- Configurable quality (1--100) and fit mode per store view
- Covers product images, CMS content, logos, and widget images
- Eliminates local image cache generation, reducing disk usage and deployment size
- Debug logging available for API troubleshooting

---

## Prerequisites

### Cloudflare

- A Cloudflare account with your domain proxied through Cloudflare (orange cloud icon enabled)
- [Cloudflare Workers](https://workers.cloudflare.com/) for full-page caching.
- [Cloudflare image transformations](https://developers.cloudflare.com/images/) enabled for image optimization.
- A manually created Cloudflare Account API Token or User API Token with Workers Scripts Edit on the account and Zone Read, Workers Routes Edit, and Cache Purge on its zones.

### Magento

| Requirement | Version |
|---|---|
| PHP | `^8.1` |
| Magento 2 / `magento/framework` | `^103.0` |
| Magento Message Queue, MySQL MQ and AMQP modules | `^100.4` |

Magento Cron must run the `consumers` group for storefront updates to reach Cloudflare. MySQL works without a RabbitMQ server. See [Queue setup and recovery](#queue-setup-and-recovery).

---

## Installation

> **Upgrading a store that already uses Cloudflare CDN for full page caching?** The Magento application ID changed from `3` to `888`. Have your developer update `system/full_page_cache/caching_application` in the store's deployment configuration during the upgrade and verify that **Full Page Cache → Caching Application** still shows **Cloudflare CDN**. Restart the [queue consumers](#queue-setup-and-recovery) so they recognize the new ID. Leave ID `3` unchanged if it belongs to another cache provider.

> **Before upgrading from the previous purge queue**, let all pending jobs finish on the old version. The upgrade removes the old queue table without migrating outstanding jobs.

1. Require the module via Composer:
   ```bash
   composer require studioraz/magento2-cloudflare
   ```

2. Enable the module and run setup:
   ```bash
   bin/magento module:enable SR_Cloudflare
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento cache:clean
   ```

---

## Configuration

### Cloudflare Images

*Admin panel — Stores → Configuration → StudioRaz → Cloudflare Images → General*

The **General** group is available at the Default, Website, and Store View scopes.

| Field | Default | Description |
|---|---|---|
| Enabled | No | Enable/disable Cloudflare image optimization for the store view. |
| Image Quality | `85` | JPEG/WebP/AVIF quality (1--100). |
| Image Fit | `none` | How image dimensions are interpreted. See [Cloudflare fit documentation](https://developers.cloudflare.com/images/image-resizing/url-format/#fit). |

**Image Fit options:**

| Value | Description |
|---|---|
| `none` | No fit constraint applied (parameter omitted). |
| `contain` | Scale down to fit within width x height, preserving aspect ratio. |
| `cover` | Resize to fill width x height, cropping if necessary. |
| `crop` | Crop to exact width x height. |
| `pad` | Resize to fit within bounds and pad remaining space. |
| `scale-down` | Like `contain`, but never scales up. |

### Cloudflare Cache

*Admin panel — Stores → Configuration → StudioRaz → Cloudflare Cache*

The **Full Page Cache** summary shows the same global values in **Default Config** and at Website scope. **Caching Application** and **TTL for public content** are read-only here. If you have System configuration access, use **Open Magento Full Page Cache settings** to go to **Stores → Configuration → Advanced → System → Full Page Cache**. Set the public TTL there in seconds (default `86400`).

**Cloudflare Cache** is **Active** when Magento uses Cloudflare CDN and Full Page Cache is enabled in Cache Management. It is **Inactive** when another application is selected or Full Page Cache is disabled. **Worker Configuration** separately compares the saved settings with the deployed Worker. For example, after a TTL change the cache can stay **Active** while the Worker shows **Redeployment Required**. [Apply saved Worker changes](#applying-saved-worker-changes) to update it.

The **Active deployment** section shows the deployment time and version. Click **Copy Version ID** to copy the full ID. In **Default Config**, the **Full Page Cache** summary also contains **Start Deploy** and **Delete Worker**. At Website scope the summary is read-only.

Use **Default Config** for credentials, diagnostics, the Worker, routes and purge settings. **Debug** applies to all websites. Magento ignores previous website overrides for this field.

| Group | Setting | Default | Description |
|---|---|---|---|
| Cloudflare Account Credentials | Account ID | Not set | Cloudflare Account ID from the dashboard. |
| Cloudflare Account Credentials | API Token | Not set | Cloudflare account or user token for deployment, routes, and purge. Stored encrypted. |
| Cloudflare Account Credentials | Validate Credentials | — | Check the entered account and token and preview available zones before saving. |
| Cloudflare Account Credentials | Debug | No | Enables module diagnostics in `var/log/srcloudflarecache.log`. Credentials are excluded. |
| Worker Configuration | Worker Name | `magento-fpc` | Name of the shared Worker. Choose it before the first deployment. |
| Worker Configuration | Worker Debug Mode | No | Adds diagnostic headers to Worker responses. |
| Worker Configuration | Enable caching of 404 responses | Yes | Cache public storefront Page Not Found responses for the global **TTL for public content**. Select **No** to skip both previously cached and new 404s after deployment. |
| Worker Configuration | Worker Zones | All accessible zones | Select which zones the shared Worker serves. |

Click **Validate Credentials** below **API Token**. Magento checks the values in the form. Leave the masked token unchanged to use the saved token. The result appears below the button and **Worker Zones** lists accessible zones. Editing either field clears the result. Validation does not save credentials, change the active zones or purge the cache.

**Select All** is enabled by default and includes newly discovered zones. Review the selection and click **Save Config**. You can then click **Start Deploy** directly. Magento checks the saved token, zone access and Cache Purge permissions before changing routes or uploading the Worker.

**Start Deploy** switches the global caching application to **Cloudflare CDN** in `app/etc/env.php` after the Worker deployment and all selected routes succeed. **Delete Worker** switches from **Cloudflare CDN** to **Varnish** after Cloudflare confirms the Worker is absent. The switch requires permission to edit Magento System configuration and a writable `app/etc/env.php`. Varnish needs to be configured in the target environment before switching back.

After either switch, Magento updates its system configuration hash automatically. If Magento reports existing unsynchronized configuration changes, run the configuration import before retrying.

While Cloudflare CDN is active, Magento keeps purging deselected zones until route cleanup confirms that their routes no longer invoke the Worker. When the last zone is cleared, **Start Deploy** switches to Varnish after successful route cleanup.

If **Worker Zones** shows an unavailable Zone ID for the saved account, verify in Cloudflare that the zone was deleted. After confirmation, use **Forget deleted zone** on that row to remove its saved selection and route records. The consumer skips pending jobs for the removed zone. The shared Worker keeps serving the other zones. If the zone still exists, restore the token's access to it.

*Admin panel — Stores → Configuration → StudioRaz → Cloudflare Cache → Purge Configuration*

**For advanced users only.** Leave these settings unchanged unless you understand how they affect cache purges and Cloudflare API usage. Changes apply without redeploying the Worker.

| Setting | Default | Description |
|---|---|---|
| Purge Batch Size | `100` | Maximum tags or URLs per message, capped at 100. A queued message stays intact if the setting changes. |
| Purge Requests Per Second | `5` | Adds one purge request every 200 ms at the Pro rate. |
| Purge Bucket Size | `25` | Maximum number of unused purge tokens that can accumulate across all websites. |
| Max Purge Attempts | `10` | Failed requests allowed per message, including throttling responses, outages and network errors. |

**Planning a large update**

- [Cloudflare Pro](https://developers.cloudflare.com/cache/how-to/purge-cache/#availability-and-limits) shares one allowance across all Pro zones in an account for tag, hostname, prefix and full purges and their corresponding invalidations. Other plans have separate allowances. Magento uses one bucket for the entire installation. Reduce the rate and burst if other tools purge these zones or a zone has a lower limit.
- Each request targets one zone and costs one token for [up to 100 tags](https://developers.cloudflare.com/cache/how-to/purge-cache/purge-by-tags/#cache-tag-limits). The same tags sent to two zones cost two tokens. An empty bucket refills in five seconds without traffic.
- Each queue sends one request at a time. While tokens remain, it can send the next request as soon as the previous one finishes. Fast responses let the queue briefly exceed 5 requests per second. Slow responses can reduce throughput below that rate.
- Each purge retry uses another token. Credential validation, zone lookups and Worker uploads leave the purge bucket unchanged.
- Magento limits all module requests, including retries, to 200 per second across all websites. Cloudflare may return HTTP 429 when you reach another [API limit](https://developers.cloudflare.com/fundamentals/api/reference/limits/) or when other clients share your quota or IP address.

**Start Deploy** checks Cache Purge access by sending a randomly generated test tag to each selected zone. These requests share the purge bucket with the queues. If Cloudflare returns HTTP 429, Magento pauses both purges and other API calls. Wait for the displayed interval before trying again.

*Admin panel — Stores → Configuration → StudioRaz → Cloudflare Cache → Worker Routes*

| Setting | Default | Description |
|---|---|---|
| Built-in Bypass Routes | Automatic | Shows exclusions for Admin, accounts, checkout, catalog search, wishlists, Login as Customer, private blocks, static files, media, Cloudflare services, health checks, REST, SOAP and `/sitemap.xml`. |
| Additional Bypass Routes | Not set | Enter one path per row. After redeployment, matching requests bypass the Worker on each selected domain and its subdomains. |

## How It Works

Cloudflare serves cached pages and asks Magento for a fresh copy on a cache miss. Magento uses tags to clear affected pages when content changes. Checkout and customer account routes bypass the Worker. With image optimization enabled, Cloudflare also adapts images to the shopper's browser.

---

## Deploying the Cloudflare Worker

The module includes a Cloudflare Worker script (`CFWorker/FPC-worker.js`) that must be deployed to your Cloudflare account for the FPC feature to work.

### Deployment Steps

1. Create an account or user API token in Cloudflare with the required permissions. Enter it with the **Account ID** under **Cloudflare Cache → Cloudflare Account Credentials** in Default Config.
2. Click **Validate Credentials** below **API Token** and check the result. Select the zones under **Worker Configuration → Worker Zones**.
3. Choose whether to enable **Worker Debug Mode**, add any extra exclusions under **Worker Routes**, and save the configuration.
4. Return to the **Full Page Cache** summary and click **Start Deploy** to configure the Worker and activate Cloudflare CDN. Check the result for each zone and review the active version and current cache engine.

### Worker logs and issues

When Magento creates a Worker, it enables [Workers Logs](https://developers.cloudflare.com/workers/observability/logs/workers-logs/) and [Issues](https://developers.cloudflare.com/workers/observability/issues/). Cloudflare stores invocation logs with 100% sampling. Tracing is disabled by default. **Request URLs in logs include query parameters**, which can contain sensitive values. Review log access and sampling in Cloudflare, especially on high-traffic stores.

In Cloudflare, open **Workers & Pages**, select the Worker and go to **Settings → Observability**. To change the percentage of requests logged, edit **Logs %** in the **Sampling** row below **Logpush**. These settings are independent of **Worker Debug Mode** in Magento.

Before each subsequent upload, Magento reads the current observability settings and sends them back unchanged, including any features you turned off. If Magento cannot read those settings, deployment stops before it changes routes or uploads the Worker. Check Cloudflare API access and retry **Start Deploy**.

### Applying saved Worker changes

Saving configuration never deploys the Worker. In **Default Config**, save any changes and click **Start Deploy** in the **Full Page Cache** summary at the top of **Cloudflare Cache**.

Hover over the help icon beside a setting to see when it requires a Worker redeployment. For zones, use the icon next to **Select All**. **System → Full Page Cache → TTL for public content** shows the Worker reminder only when the selected application is Cloudflare CDN.

Magento shows a warning after you save changed deployment settings. Other administrators can see **Worker Configuration** in the summary at the top of **Cloudflare Cache**.

| Status | What to do |
|---|---|
| Up to Date | The saved settings match the last successful Magento deployment and its active version. No action is needed. |
| Redeployment Required | Review the changes and click **Start Deploy**. Restoring the previous settings also clears a pending change. |
| Deployment Incomplete | Check the error and retry the failed operation. Some routes or Worker settings may already have changed. |
| Not Verified | Magento cannot confirm a match. For a Worker deployed before this feature was installed, the next successful manual deployment establishes the comparison. Check access and any external changes first. |
| Not Deployed | Complete the initial deployment steps above. |
| No Zones Selected | Select zones, save the configuration and click **Start Deploy** to resume using the Worker. |
| Not Configured | Save the account ID and API token in **Default Config**. |
| Unsaved Changes | Save the edited credentials or Worker name to check the new configuration. |

Worker Debug Mode, 404 caching, global public TTL, selected zones, effective routes and the bundled Worker script affect this status. Changes to the Admin URL, store codes or URL rewrites can change the routes. Reordering rows, entering the same route twice, changing Magento logging or editing purge queue settings does not require deployment. The comparison uses the zones last discovered by Magento and does not audit manual changes to routes in Cloudflare.

### Caching Page Not Found responses

In **Default Config → Worker Configuration**, save **Enable caching of 404 responses** and click **Start Deploy** in the **Full Page Cache** summary. The setting applies to all selected zones. Magento allows shared caching for its standard public guest 404 page when the layout is cacheable. The Worker preserves the HTTP 404 status and uses the same public TTL as regular pages. Private responses and requests that bypass the Worker remain excluded.

When Magento can identify a disabled product, the 404 page carries its product tag. Enabling the product invalidates that copy through the purge queue. Allow time for indexing and queue processing. Magento may also invalidate pages that share category tags with the product.

A URL that has never matched a product may have no product tag. If you publish a page at that URL, clear the affected cache or wait for the public TTL to expire.

### Worker Environment Variables

Magento supplies these bindings during deployment:

| Variable | Type | Description |
|---|---|---|
| `DEBUG` | Boolean | Enables diagnostic `X-FPC-*` response headers for debugging. |
| `DEFAULT_TTL` | Number | Fallback TTL for cacheable responses, taken from Magento's global **Full Page Cache > TTL for public content** (`system/full_page_cache/ttl`). |
| `CACHE_404` | Boolean | Enables reads and writes of public HTML 404s. Defaults to `true`. |
| `BYPASS_PATHS` | String | Present only for older exclusions that still require substring matching. Manage them under **Additional Bypass Routes**. |

The Worker ignores over 50 marketing parameters, including `gad_campaignid`, when looking up a page and forwarding the request to Magento. Shoppers keep the campaign URL in their browser and receive the same cached page as visitors using the original link.

### Worker Routes

Open **Default Config → Cloudflare Cache → Worker Routes**. Magento excludes the actual Admin path on every selected domain and its subdomains, even when the Admin runs on a private host. A dedicated Admin hostname also gets a full-host exclusion in its own selected zone. Protect the Admin at the origin. A bypass route does not restrict access.

**Before deploying**, check the [Cloudflare Cache Rules](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/) in each selected zone. They still apply when a request skips the Worker. Exclude Admin and private requests, including accounts, checkout, wishlists, Login as Customer and private blocks, from any rule that forces caching or ignores the store's cache headers.

Customer accounts, checkout, catalog search, wishlists (`/wishlist` and `/wishlist/*`), Login as Customer (`/loginascustomer/*`) and private blocks (`/page_cache/block/render/*`) follow each storefront's base path, URL rewrite setting and store code. For example, with URL rewrites enabled the cart uses `/checkout/cart/`. With rewrites disabled it uses `/index.php/checkout/cart/`. Magento generates the form each storefront uses. Direct paths such as `/media/*`, `/rest/*`, `/soap/*` and `/sitemap.xml` stay at the domain root. Custom entries stay literal.

Under **Additional Bypass Routes**, click **Add Route** and enter one path per row. Use **Delete** to remove a row. Omit the hostname, query string and fragment. Paths are case-sensitive. Only a final wildcard is allowed. A site-wide wildcard is rejected.

| Entry | Requests that skip the Worker |
|---|---|
| `/feeds` or `/feeds/` | The exact address `/feeds` and everything under `/feeds/`, including `/feeds/items.xml?lang=en`. |
| `/feeds/*` | Only `/feeds/` and paths below it. |
| `/feeds*` | Any address starting with `/feeds`, including `/feeds?lang=en` and `/feedstore`. |

Save changes and click **Start Deploy** for additions, edits and removals. Magento installs [routes without a script](https://developers.cloudflare.com/workers/configuration/routing/routes/#matching-behavior) on each selected domain and its subdomains before uploading the Worker. Deployment removes obsolete routes only when Magento still owns them. Cloudflare allows [1,000 routes per zone and 1,000 routed zones per Worker](https://developers.cloudflare.com/workers/platform/limits/#routes-and-domains). Leave space for new routes while existing routes are still active.

Existing **Additional Bypass Paths** appear in the same table. Magento converts supported prefixes to routes and preserves the original substring match inside the Worker until you edit or remove the row. Existing fragments that cannot become routes keep their previous behavior.

<img width="1722" height="792" alt="Screenshot 2026-04-02 at 00 07 42" src="https://github.com/user-attachments/assets/7cd66c65-baf0-43f4-b710-394460d15ee4" />

Cloudflare compares the full URL including the query string. Requests such as `/checkout?step=1`, `/wishlist?ref=email` and `/sitemap.xml?v=2` may still reach the Worker. The Worker skips cache lookup and storage for these requests. Magento clears the customer vary cookie on logout even when Cloudflare skips the Worker.

The Worker caches GraphQL GET responses when Magento marks them public and supplies cache tags. Store, currency and customer context separate cache entries. If a request includes `X-Magento-Cache-Id`, Magento must return the same ID. Private queries, POST requests and authenticated requests without a cache ID bypass caching. Adding `/graphql` to the bypass routes also disables caching of public GraphQL queries.

The Worker removes `Set-Cookie` from cacheable responses on both the first request (MISS) and subsequent requests (HIT). Requests that bypass the cache and responses that change the shopper's Magento cache context can still set cookies.

The built-in sitemap route matches only `/sitemap.xml`. For other locations such as `/sitemap_index.xml`, add an **Additional Bypass Route** if needed. The Worker can still cache `/robots.txt` when the origin permits it.

### Magento home page speed

<img width="740" height="340" alt="Screenshot 2026-04-01 at 23 08 31" src="https://github.com/user-attachments/assets/31198bef-d206-452e-a00e-de275caf52eb" />

---

## Automatic Cache Purging

The module sends the same Magento cache tags to the selected zones and to deselected zones whose routes still invoke the Worker. Each zone purges matching content and has its own result and retry state in the queue.

### Queue setup and recovery

All storefront purges use Magento Message Queue. Magento publishes after the outer transaction commits or the local cache operation finishes. A busy import can take longer to appear on the storefront. Repeated tags can share one request while pending. A change arriving during a request gets a separate purge.

1. Follow the [installation steps](#installation), then run `bin/magento queue:config:status` to check the queue configuration.
2. Keep Magento Cron running every minute, including the `consumers` group. Enable `cron_consumers_runner/cron_run`. If it has an allowlist, include `sr.cloudflare.db` and, for RabbitMQ, `sr.cloudflare.amqp`. Use one process per queue. No separate process manager is required.
3. Magento selects the transport from `queue/default_connection` or the available connection in `app/etc/env.php`. MySQL works on its own. With AMQP the MySQL reader also runs so it can process jobs when RabbitMQ does not confirm publication. Keep the Magento MySQL MQ and AMQP modules installed. An uncertain confirmation can cause an extra purge.
4. After changing transport or deploying code, run `bin/magento queue:consumers:restart`. Check the next `consumers_runner` run and the reader start messages. Drain RabbitMQ before permanently removing its connection.

Waiting for local quota costs no attempts. An HTTP 429 counts as a failed attempt and pauses new requests from both queues and Admin for `Retry-After` (one second if absent). Requests already authorized can finish. The purge bucket restarts empty after the pause. At the Pro rate the first token takes another 200 ms.

Failed sends retry after 1, 2, 4, 8, 16 and then 30 seconds unless the API provides a retry interval. At the attempt limit the module logs **Failed** and closes that delivery. If both transports fail at publication, the Magento write continues and the module logs a critical error. A process crash between commit and publication can also leave stale content. After correcting the cause, save the item again or refresh the affected cache to create a fresh purge. Until then, a page may stay cached until its TTL expires.

### What triggers a cache purge

- Saving a product or category
- Mass product attribute or status updates
- Applying catalog price rules
- Changing currency rates or symbols
- Saving system configuration
- Changing theme assignments
- Reindex operations

### What triggers a full cache flush

- Clicking "Flush Magento Cache" or "Flush Cache Storage" in Cache Management
- Cleaning the media or catalog image cache
- Refreshing a specific cache type

> **Note:** Even a "full" flush only purges cached pages for your site. It preserves the Cloudflare Image Transformations cache, so your optimized images remain available without re-processing.

---

## Image Optimization

When image optimization is enabled (**General > Enabled = Yes**), the module rewrites image URLs from their standard Magento paths to the Cloudflare image transformations endpoint:

```
https://example.com/cdn-cgi/image/format=auto,metadata=none,quality=85,width=300,height=300/media/catalog/product/image.jpg
```

### Supported image types

- Product catalog images (thumbnails, listings, gallery)
- Product media gallery URLs
- CMS page and block images
- Store logo
- Widget images
- Mirasvit catalog label badges (if [Mirasvit CatalogLabel](https://mirasvit.com/) is installed)

When enabled, Magento's local image cache generation is skipped entirely. Images are served directly from Cloudflare, eliminating the `/pub/media/catalog/product/cache/` directory and reducing disk usage.

---

## Troubleshooting

**Images are not being resized / URLs are not rewritten**

- Ensure **General > Enabled** is set to **Yes** for the applicable scope (Store View).
- Check that your Cloudflare zone has [Image Transformations](https://developers.cloudflare.com/images/) enabled.
- Verify the image URL contains `/cdn-cgi/image/` -- if it does not, check whether another plugin or cache is serving a stale URL.

**Cache is not being purged after product/category save**

- Use **Validate Credentials** to verify the account and list accessible zones. Make sure the API token has **Cache Purge** permission on each selected zone.
- Confirm that Cloudflare is selected as the caching application in **Stores > Configuration > Advanced > System > Full Page Cache > Caching Application**.
- Check `bin/magento queue:consumers:list` for registration. Verify running processes and successful `consumers_runner` entries in `cron_schedule`. Check the cron group and allowlist if no reader starts.
- Inspect `var/log/srcloudflarecache.log` for starts, stops, fallback, pauses, recovered jobs and terminal errors even with Debug disabled. Enable Debug in Default Config for timing summaries and API diagnostics.
- For MySQL, inspect the matching topic in `queue_message` and its rows in `queue_message_status`. For RabbitMQ check ready and unacknowledged messages. After a reader crash, the next reader recovers incomplete deliveries. A successful response followed by a crash before acknowledgement can result in another purge.

**Pages are always served from origin (no CDN HIT)**

- Confirm the Cloudflare Worker is deployed and routed to your domain.
- Check that `Cache-Tag` headers are present in origin responses (visible in browser DevTools or `curl -I`).
- Check `X-FPC-*` headers in the response (requires `DEBUG=true` in worker env).
<img width="669" height="432" alt="Screenshot 2026-04-01 at 23 09 18" src="https://github.com/user-attachments/assets/2fec62e5-982a-4ee1-87a3-0c653a7c7cb6" />

**Worker debug headers missing**

- Check **Worker Routes** first. Requests that skip the Worker have no `X-FPC-*` headers even with debug mode enabled.
- Enable **Worker Configuration → Worker Debug Mode**, save the configuration, and run **Start Deploy**.

**Images are served in original format instead of WebP/AVIF**

- Verify that your Cloudflare zone has [Image Transformations](https://developers.cloudflare.com/images/) enabled.
- Check the browser's `Accept` header includes `image/webp` or `image/avif`.
- Confirm the image URL uses the `/cdn-cgi/image/format=auto,...` format -- the `format=auto` parameter is what enables format negotiation.

---

## Contributing

For local cache verification, see the [Playwright setup and test guide](Test/Playwright/README.md). The portable HTTP checks and the nine Cloudflare Worker checks run without a browser. The full suite also checks login, logout, customer sections and guest carts.

Contributions are welcome! Please feel free to submit issues and pull requests.

1. Fork the repository
2. Create your feature branch (`git checkout -b (feature/bugfix)/my-feature`)
3. Commit your changes
4. Push to the branch (`git push origin feature/my-feature`)
5. Open a Pull Request

Please follow the [Magento 2 coding standards](https://developer.adobe.com/commerce/php/coding-standards/).

---

## License

This project is licensed under the [MIT License](LICENCE).
