# TADL Page Cache features

Serve public pages from a bounded disk cache.

- Cache all eligible public pages as people visit them, or choose individual pages. Exclude specific paths in all-pages mode.
- Bypass signed-in visitors, search results, and requests with cookies. Bypass URLs with GET parameters by default, with an option to cache separate variants for approved public parameters.
- Clear cached pages automatically after common content edits, or clear them immediately from the dashboard.
- See cached paths, disk usage, and expiry in the Contents panel.
- Test an anonymous request from the dashboard to see whether it hit the cache or why it skipped caching.
