=== TADL Page Cache ===
Requires at least: 6.5
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 0.6.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Serve public pages from a bounded disk cache.

== Description ==

For setup and instructions, visit https://wordpress.tools.tadl.org/plugins/tadl-page-cache.

== Changelog ==

= 0.6.3 =
* Clear cached pages when an attachment is edited or a category or tag is removed directly from a post.

= 0.6.2 =
* Keep cached pages warm when PDF Embed records views and downloads.
* Clear cached pages when the TADL theme display settings or Newsletter Feed URL change.
* Share catalog update checks and verify downloaded ZIPs against the published SHA-256 checksum.

= 0.6.1 =
* Cache public GET forms without requiring a search landmark.
* Refresh the stock Mailchimp Top Bar 1.7.8 form timestamp when serving a cache hit.

= 0.6.0 =
* Set up private cache storage automatically or use an existing directory picked in Settings.
* Clean up owned cache files and marked configuration entries when WordPress deletes the plugin.
* Keep homepage exclusion in the regular path and Contents controls.

= 0.5.0 =
* Add the missing WP_CACHE setting on enable when the local wp-config.php can be safely updated.
* Recognize TADL page cache hits in WordPress Site Health.

= 0.4.1 =
* Cache public The Events Calendar views and embedded calendars while their guest calendar token is fresh.

= 0.4.0 =
* Add on-demand caching for all eligible public pages, with exact path exclusions.
* Add a default-on bypass for GET parameters and optional caching for approved public query variants.
* Give Settings, Contents, and Cache tester their own tabs and extend diagnostics for the new modes.

= 0.3.0 =
* Add a searchable WordPress page picker, a homepage shortcut, and individual path removal.
* Keep existing cache selections and support exact paths for other public routes.

= 0.2.0 =
* Add a Contents panel showing cached paths, sizes, and expiration times.
* Add an anonymous cache tester that reports why a selected page was skipped.

= 0.1.4 =
* Keep Avada's automatic view-count updates from clearing the cache during each public render.

= 0.1.3 =
* Preserve The Events Calendar REST API discovery headers on cached public pages.

= 0.1.2 =
* Add a Clear Page Cache button to the admin toolbar.
* Cache anonymous requests when Apache passes an empty authorization variable. Requests with authorization credentials still bypass the cache.

= 0.1.1 =
* Allow public pages with password-field CSS in their theme styles. Password inputs still bypass the cache.
* Keep public HTML cacheable when PHP compresses the response.

= 0.1.0 =
* Cache selected public HTML pages on disk, with a short lifetime, automatic invalidation, and an admin purge button.
