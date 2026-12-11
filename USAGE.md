# TADL Page Cache user guide

TADL Page Cache saves rendered HTML for public pages on demand. It works with single-site WordPress and keeps a bounded cache on disk.

## Install

Install and activate [TADL Site Versions](https://wordpress.tools.tadl.org/plugins/tadl-site-versions) first. Download the published TADL Page Cache ZIP from the catalog. In WordPress, choose **Plugins → Add New Plugin → Upload Plugin**, select the ZIP, and choose **Install Now**. Select **Activate Plugin**.

## Enable the page cache

1. Open **Settings → TADL Page Cache**. Leave **Cache directory** blank for automatic storage, or enter an existing writable directory outside the web root. The plugin creates a private subdirectory for this installation. A `TADL_PAGE_CACHE_DIR` setting already in `wp-config.php` takes precedence.
2. Choose **All public pages** to cache eligible pages as people visit them. Enter exact paths to exclude pages that need to stay dynamic. Choose **Selected pages** to build a list using the page picker, **Add homepage**, or **Add exact path**. Use the canonical trailing slash when entering a path.
3. Leave the lifetime at 120 seconds for an initial trial, then choose **Enable page cache**. WordPress must be able to write `wp-content/advanced-cache.php`. If another plugin already owns that drop-in, disable its page cache and follow its removal instructions first.

**Enable page cache** adds a missing `WP_CACHE` setting and records any directory entered in Settings in a standard writable `wp-config.php`. Automatic edits require private staging on the same filesystem. Sites with host-managed or read-only configuration can set `WP_CACHE` to `true` and optionally set `TADL_PAGE_CACHE_DIR` through their usual configuration process. If `WP_CACHE` disappears from a site with saved cache settings, choose **Restore page cache**.

Use the site's canonical host and scheme. The cache bypasses requests with cookies, authentication, explicit revalidation, and proxy rewrite or forwarding headers. Responses with private cache headers, cookies, unexpected headers, or a detected form token stay dynamic. Verify public pages with the theme and plugins that will serve them.

Public GET forms such as searches and filters can appear on cached pages. Pages with POST forms stay dynamic by default. The stock Mailchimp Top Bar 1.7.8 signup can appear on a cached page because each hit refreshes its anti-spam timestamp. WordPress still handles every POST submission directly.

Public views and embedded calendars from The Events Calendar can be cached when they render the current guest token for calendar navigation. These entries expire within the token's remaining lifetime. The calendar still processes navigation, search, and filters through its own endpoints.

Existing installations keep their selected paths and continue in **Selected pages** after the upgrade. Switch to **All public pages** and choose **Save changes** to enable it. Exclusions match exact paths, so excluding `/events/` still allows an eligible child path such as `/events/archive/`.

### URLs with GET parameters

**Bypass URLs with GET parameters** is checked by default. Leave it checked to keep URLs such as `/events/?month=may` dynamic. To cache query variants, uncheck it and enter up to 16 names under **Approved GET parameters**, separated by spaces or commas. Every parameter in a request must be approved. Each full URL gets its own entry, so `/events/?month=may`, `/events/?month=june`, and `/events/` stay distinct. WordPress searches, previews, and requests with recognized authentication or token parameters stay dynamic.

## Check a page

Open the **Contents** tab under **Settings → TADL Page Cache**. In **All public pages** mode, it shows entries currently held on disk with their size and expiry. Use **Do not cache** beside an entry to exclude its exact path and its query variants immediately. In **Selected pages** mode, Contents also shows selected paths that lack an entry. The disk total includes older files that the cache will replace as it fills.

On the **Cache tester** tab, enter a public path such as `/about/` and choose **Test page**. Include the query string to test a URL with GET parameters. The tester makes two signed-out requests to the site's canonical address. It shows whether each request served a cached copy, stored a fresh copy, or skipped caching and why. Testing can warm the page. If WordPress cannot reach the page or the request never reaches the cache, the tester reports what it could observe.

Send two anonymous GET requests to the exact path. Inspect the page-cache response header in browser developer tools or with `curl`.

```sh
curl -sS -D - -o /dev/null https://example.org/about/
```

`X-TADL-Page-Cache: MISS` means WordPress rendered the page. A repeated `MISS` can mean the result was ineligible for storage. `HIT` means the HTML came from disk. A missing header can indicate a bypass. Opening the page while signed in will use WordPress directly.

WordPress Site Health recognizes `X-TADL-Page-Cache: HIT` on its homepage checks.

## Freshness and rollback

Changing the TADL theme search, navigation or section visibility settings or the Newsletter Feed URL clears the page cache. PDF Embed view and download counts leave cached pages in place.

Publishing, editing public content, and changing common display settings clears cached pages. External feeds and time-based displays refresh as their cached pages expire. Administrators can select **Clear Page Cache** in the toolbar or **Clear cache** under **Settings → TADL Page Cache** after an urgent correction. Use **Disable page cache** or deactivate the plugin to remove its drop-in and clear its stored pages.

If the dashboard is unavailable, add `define( 'TADL_PAGE_CACHE_DISABLED', true );` in `wp-config.php` above `wp-settings.php` to bypass the cache immediately. Clear the cache before removing that line.

You can save up to 64 selected or excluded paths. Each installation retains up to 64 cached entries at a time, including query variants. Each stored HTML body is capped at 512 KiB. The maximum lifetime is five minutes. All entries share an approximately 33 MiB disk budget per installation, with room for one temporary write. Keep existing WordPress cron scheduling in place.

## Uninstall

Under **Plugins → Installed Plugins**, deactivate TADL Page Cache, then choose **Delete**. WordPress runs the plugin's cleanup for its drop-in and private cache files. On writable supported configurations, it also removes the exact marked `wp-config.php` entries the plugin added. Existing unmarked settings and custom base directories stay in place. If another page-cache drop-in is present, cleanup preserves `WP_CACHE`.

## Updates

Open **Dashboard → Updates** and choose **Check again**. Select TADL Page Cache when a newer release appears and choose **Update Plugins**. To receive automatic updates, use **Enable auto-updates** beside TADL Page Cache under **Plugins → Installed Plugins**.
