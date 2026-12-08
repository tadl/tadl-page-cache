# TADL Page Cache user guide

TADL Page Cache saves rendered HTML for public pages you select. It works with single-site WordPress and stores pages on disk.

## Install

Install and activate [TADL Site Versions](https://wordpress.tools.tadl.org/plugins/tadl-site-versions) first. Download the published TADL Page Cache ZIP from the catalog. In WordPress, choose **Plugins → Add New Plugin → Upload Plugin**, select the ZIP, and choose **Install Now**. Select **Activate Plugin**.

## Enable the page cache

1. Create a private cache directory outside the web document root. Give the PHP user write access. Use a separate directory for each WordPress installation. The plugin creates a private subdirectory for its cache files.
2. Add the following settings to `wp-config.php` above the line that loads `wp-settings.php`. Use your actual private cache directory and edit an existing `WP_CACHE` definition in place.

   ```php
   define( 'WP_CACHE', true );
   define( 'TADL_PAGE_CACHE_DIR', '/var/cache/example-wordpress' );
   ```

3. Open **Settings → TADL Page Cache**. Search for a published WordPress page and add it from the results, or use **Add homepage**. For other public routes, add an exact URL path such as `/events/`, including its canonical trailing slash. Leave out pages that vary by visitor, have forms other than an ordinary GET search, or need to show schedule and feed changes immediately.
4. Leave the lifetime at 120 seconds for an initial trial, then choose **Enable page cache**. WordPress must be able to write `wp-content/advanced-cache.php`. If another plugin already owns that drop-in, disable its page cache and follow its removal instructions first.

Use the site's canonical host and scheme. The cache bypasses requests with cookies, authentication, query strings, explicit revalidation, and proxy rewrite or forwarding headers. Responses with private cache headers, cookies, unexpected headers, or a detected form token stay dynamic. Verify public pages with the theme and plugins that will serve them.

To change the selection, add more pages or remove individual paths under **Settings → TADL Page Cache**, then choose **Save changes**. Existing paths carry forward when you update the plugin.

## Check a page

Open **Settings → TADL Page Cache**. **Contents** shows which configured paths have a fresh, expired, or empty entry, along with their size and expiry. The disk total includes older files that WordPress no longer serves and will replace as the cache fills.

In **Cache tester**, enter a public path such as `/about/` and choose **Test page**. The tester makes two signed-out requests to the site's canonical address. It shows whether each request served a cached copy, stored a fresh copy, or skipped caching and why. Testing can warm the selected page. If WordPress cannot reach the page or the request never reaches the cache, the tester reports what it could observe.

Send two anonymous GET requests to the exact path. Inspect the page-cache response header in browser developer tools or with `curl`.

```sh
curl -sS -D - -o /dev/null https://example.org/about/
```

`X-TADL-Page-Cache: MISS` means WordPress rendered the page. A repeated `MISS` can mean the result was ineligible for storage. `HIT` means the HTML came from disk. A missing header can indicate a bypass. Opening the page while signed in will use WordPress directly.

## Freshness and rollback

Publishing, editing public content, and changing common display settings clears cached pages. External feeds and time-based displays refresh as their cached pages expire. Administrators can select **Clear Page Cache** in the toolbar or **Clear cache** under **Settings → TADL Page Cache** after an urgent correction. Use **Disable page cache** or deactivate the plugin to remove its drop-in and clear its stored pages.

If the dashboard is unavailable, add `define( 'TADL_PAGE_CACHE_DISABLED', true );` in `wp-config.php` above `wp-settings.php` to bypass the cache immediately. Clear the cache before removing that line.

Up to 64 paths can be saved. Each stored HTML body is capped at 512 KiB. The maximum lifetime is five minutes. All entries share an approximately 33 MiB disk budget per installation, with room for one temporary write. Keep existing WordPress cron scheduling in place.

## Updates

Open **Dashboard → Updates** and choose **Check again**. Select TADL Page Cache when a newer release appears and choose **Update Plugins**. To receive automatic updates, use **Enable auto-updates** beside TADL Page Cache under **Plugins → Installed Plugins**.
