=== Hermes Polylang Auto Linker ===
Contributors: sixweb3
Requires at least: 6.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Admin-only REST bridge that links complete Polylang translation groups from one explicit language-to-post-ID map. Never guesses relations from titles or slugs.

== Description ==
Multilingual publishing is easy to create but hard to link: Polylang Free does not expose a translation-group write over REST.
This plugin adds two admin-only endpoints, POST /wp-json/hermes-polylang/v1/link (posts) and /link-page (pages).
Your publisher creates and publishes every language version, then submits one complete map. The plugin validates
permission, types, published state, languages and group conflicts, takes a site-scoped DB advisory lock, saves via
Polylang's public API, and reads back the full group before reporting success. Drafts, partial maps, duplicate IDs
and conflicting groups fail closed. Successful links append one audit line to the PHP error log (source ID and
language count only). No front-end hooks, no tables, no cron, no external calls.

== Installation ==
1. Upload the plugin zip via Plugins > Add New > Upload, then activate.
2. Confirm Polylang is active with the languages you need.
3. Call the endpoints with an administrator Application Password (Basic auth over HTTPS).

== Changelog ==
= 1.1.2 =
* Cap post IDs at int32 max in sanitize_source_id.
* Add audit log line on successful linking.
= 1.1.1 =
* Page linking with language assignment, lock revalidation and readback.
= 1.1.0 =
* Initial post linking endpoints.
