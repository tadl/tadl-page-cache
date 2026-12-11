# TADL Page Cache

Serve public pages from a small disk cache. See [setup and testing](USAGE.md).

## Development

Run `php tests/runtime.php`, `php tests/storage.php`, `php tests/contents.php`, `php tests/probe.php`, `php tests/tester.php`, and `php tests/wp-config.php`. Lint the PHP files. Install the catalog ZIP in a disposable WordPress site and check automatic and custom storage, activation and deletion, signed-in and cookie-bearing requests, and cache hits before and after an edit. Check both cache scopes, exact exclusions, and distinct cache entries for approved query variants. Test the Contents panel, Cache tester, and Site Health using a local server that can answer a second request while the settings page is waiting.

Run `php tests/forms.php /path/to/wordpress` to check form handling with the WordPress HTML API.

Run `TADL_CACHE_INTEGRATION=1 php tests/invalidation.php /path/to/wordpress` against a fresh disposable local installation with Page Cache and Site Stats active. This creates synthetic posts, writes cache entries, changes display and tracking options and checks both warm pages after each change. Discard the fixture afterward.

The installed `advanced-cache.php` is a stable loader. Keep it compatible across upgrades and put runtime changes in `includes/runtime.php` and `includes/store.php`. The plugin compares the loader byte for byte before managing its installed copy. Keep package paths, version fields, and the changelog in sync. See the [TADL WordPress development guide](https://github.com/tadl/TADLWordpress/blob/main/AGENTS.md).

## Invalidation

Edits to published posts and their metadata, public comment changes, terms, menus, theme changes, and selected presentation settings clear the cache for this site. The disk cache uses a new random generation after each purge. Renders that began before a purge are discarded if they finish afterward.

Integrations can call `do_action( 'tadl_page_cache_purge' )` after a successful background update to public content. Example integrations include feed refresh jobs and custom database imports. Invoke it after the write completes so the next render sees the updated data.

## License

[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html)
