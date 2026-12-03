---
status: accepted (owner ruling)
---

# WordPress 6.6 is the floor; the outbox settings are read in one query, and their defaults stay in code

Until 0.9.2 tangible-ddd stated no WordPress version anywhere, and its harness tested exactly one release (7.1.2), so nothing stopped the framework from calling a function newer than the sites its consumers run on. The floor is 6.6, the minimum tangible-lms and tangible-quiz already declare (July 2024). The plugin header says `Requires at least: 6.6`, which is what WordPress enforces at activation, and the full gate runs the WordPress integration suite on the newest 6.6 release (`WP_FLOOR_VERSION` in `tests/harness/refs.lock`) as well as on the current one, so the floor is tested rather than claimed. Raising it is a new ADR, in the release whose code first needs the newer API.

The first use is the outbox settings. Nothing writes the nine `<prefix>_outbox_*` options, so on most sites none has a row and none is autoloaded, and WordPress queries a missing option on its first read in a request: reading them one by one cost nine queries per request that each found nothing (reported by Igor Zinovyev, #85). `WpOptionsOutboxConfigReader` now fetches all nine first with `wp_prime_option_caches()` (WordPress 6.4), one query that also caches the misses for the request. Rejected: writing the defaults into `wp_options` with autoload on (#85). It saves the remaining query, but a stored default can no longer be told from a value someone chose, and a default changed in a later release would never reach a site that already has the row. Deferred: one autoloaded option holding only the settings someone has overridden, created by a migration, which would cost no query at all; it is worth doing if the outbox gains more settings.
