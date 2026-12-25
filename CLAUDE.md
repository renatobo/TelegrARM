# TelegrARM - Claude AI Developer Guide

## Project Overview

TelegrARM is a WordPress plugin that bridges ARMember membership plugin with Telegram, enabling automated notifications for user events. This plugin serves as an extensible framework for Telegram-based notifications.

[AGENTS.md](AGENTS.md) holds the distribution strategy and the supported release paths. Keep the two files consistent when changing either.

## Architecture

### Core Components

- **[telegrarm.php](telegrarm.php)** - Main plugin file with conditional hook initialization
- **[telegrarm_settings.php](telegrarm_settings.php)** - WordPress admin settings interface
- **[includes/](includes/)** - Config, debug logger, message formatter, Telegram client, delivery queue, upgrader
- **[admin/telegrarm-field-discovery.php](admin/telegrarm-field-discovery.php)** - Cached ARMember field discovery for the mapping builder
- **[telegrarm_update_profile_external.php](telegrarm_update_profile_external.php)** - Profile update notification handler
- **[telegrarm_after_new_user_notification.php](telegrarm_after_new_user_notification.php)** - New user registration notification handler
- **[uninstall.php](uninstall.php)** - Plugin cleanup on uninstall

### Plugin Structure

```
TelegrARM/
├── telegrarm.php                               # Main plugin file
├── telegrarm_settings.php                      # Admin settings page
├── includes/class-telegrarm-*.php              # Config, logger, formatter, client, queue, upgrader
├── admin/telegrarm-field-discovery.php         # ARMember field discovery (cached, admin-only)
├── assets/                                     # admin.css, admin.js, SVGs
├── tests/ + stubs/                              # Pure unit tests, no WordPress
├── scripts/                                    # phpunit, psalm, validate-package wrappers
├── release-notes/<version>.md                  # Required per release
├── telegrarm_update_profile_external.php       # Profile update hook
├── telegrarm_after_new_user_notification.php   # New user hook
└── uninstall.php                               # Cleanup script
```

## Technical Requirements

- **WordPress:** 7.0+
- **PHP:** 8.4+ (tested up to PHP 8.6)
- **Dependencies:** ARMember plugin
- **External Services:** Telegram Bot API

## Local Development

No `composer.json` or `vendor/`. Tooling is phars in gitignored `.tools/`, run via wrappers that need `chmod +x` on first use:

- `./scripts/phpunit` - unit tests
- `./scripts/psalm` - checksum-verified Psalm 7.51.0 on PHP 8.6 (must report "No errors found")
- `phpcs --standard=phpcs.xml.dist` - not vendored; `composer global require wp-coding-standards/wpcs dealerdirect/phpcodesniffer-composer-installer` first
- `shellcheck build.sh release.sh scripts/*` - matches the shellcheck CI job
- `./build.sh && ./scripts/validate-package <zip>` - matches the package CI job

All five must pass before a release; CI runs exactly these.

## Key Design Patterns

### Conditional Hook Loading
The plugin uses `telegrarm_init_hooks_conditionally()` to dynamically load notification handlers based on settings, ensuring minimal overhead when features are disabled.

### Modular Notification System
Each notification type is implemented in a separate file and loaded only when enabled, making the codebase extensible for new notification types.

### Queue Payload Indirection
`TelegrARM_Delivery_Queue` stores each payload in a randomized, non-autoloaded option (`telegrarm_job_*`) and passes only an opaque ticket as the cron argument. Never pass the payload itself: WP-Cron args live in the autoloaded `cron` option, and payloads carry member PII (phone, names, message body).

Do not move payloads back to transients. With a persistent object cache a transient is volatile while the cron entry is DB-durable, so a `wp_cache_flush()` between enqueue and delivery loses the message silently. Options do not self-expire, hence the explicit `expires` field and the daily `telegrarm_cleanup_deliveries` GC event.

`schedule()` reuses the same ticket on the pacing and retry paths. `wp_schedule_single_event()` refuses a duplicate hook+args pair within ten minutes, so retain a refused retry only when the exact ticket still has a scheduled event. Preserve the destination fingerprint and not_before timestamp on every retry.

Delivery still depends on WP-Cron, which only runs on visitor requests. `TICKET_TTL` is the loss horizon on a quiet site.

`process()` discards legacy jobs without a destination fingerprint.

## WordPress Integration Points

### ARMember Hooks
- `arm_member_update_meta` + `arm_record_activity` (`type` `update_profile`) - Profile updates. The first captures the member's submission (flag `0` only), the second sends it. Both ARMember Lite and Pro fire this pair, and Lite disables its own form handler when Pro is active. Do not hook `arm_update_profile_external`: only Pro fires it, so Lite sites never notify
- `arm_after_new_user_notification` - Triggered when new users register

### WordPress Options
Plugin settings are stored in WordPress options table with the `telegrarm_` prefix:
- `telegrarm_profile_update` - Enable/disable profile update notifications
- `telegrarm_after_new_user_notification` - Enable/disable new user notifications
- `telegram_bot_api_token` - Telegram Bot API token
- Additional settings for channel IDs and field mappings

## Development Guidelines

### Adding New Notification Types

1. Create a new PHP file: `telegrarm_[event_name].php`
2. Implement the notification function
3. Add option check in `telegrarm_init_hooks_conditionally()`
4. Add settings UI in `telegrarm_settings.php`
5. Update documentation

### Test Harness
Tests are pure unit tests with no WordPress loaded. `tests/bootstrap.php` defines WP constants and loads `stubs/wordpress-stubs.php`. Any WordPress function newly used in runtime code needs a stub there, and any new WP constant (e.g. `HOUR_IN_SECONDS`) needs defining in the bootstrap. Stubs hold state in `$GLOBALS['telegrarm_test_*']`.

## Common Tasks

### Updating Version Number
Prepare the four version references in a release PR; follow `AGENTS.md` for label/merge publication:
1. Plugin header `Version:` in [telegrarm.php](telegrarm.php)
2. `BONO_TELEGRARM_VERSION` constant in [telegrarm.php](telegrarm.php)
3. `Stable tag` in [readme.txt](readme.txt)
4. `Version` in [readme.txt](readme.txt)

### Adding Settings
1. Register option in `telegrarm_settings.php`
2. Add settings field to admin page
3. Implement sanitization callback
4. Update uninstall script if needed

### Debugging
- Enable WordPress debug mode (`WP_DEBUG`, `WP_DEBUG_LOG`) and the plugin's opt-in `telegrarm_debug_logging` option; the logger is silent without it
- `TelegrARM_Debug_Logger::redact()` blanks any context key matching `/token|secret|authorization|password|phone|email|name|message|text/i`. A key called `name` or `text` logs as `[redacted]` with no error. Use `method`, `target`, `attempt`, `status_code`
- Log lines are the only queue diagnostic: `queued` / `sent` bracket a healthy delivery, and each drop path has its own distinct message

### Static Analysis Gotchas
- Psalm rejects top-level `global $wpdb;` (`InvalidGlobal`); PHPCS rejects `$wpdb = $GLOBALS['wpdb'];` (`WordPress.WP.GlobalVariablesOverride`). Wrap DB access in a function and use `global $wpdb;` inside it, as [uninstall.php](uninstall.php) does.
- `phpcs:ignore` justifications are read as claims. Verify the claim is true before writing it.

## Release Process

The supported release path is the labelled-PR workflow documented in `AGENTS.md`. Align version metadata and add `release-notes/X.Y.Z.md`, apply `release` before merge, and inspect publication afterward. Existing CI, ZIP validation, checksum and provenance checks are retained. The old Manual Release/tag-triggered workflows are removed; `release.sh` refuses direct tagging. Do not restore them alongside the new publisher.

## External Resources

- [Telegram Bot API Documentation](https://core.telegram.org/bots/api)
- [ARMember Documentation](https://www.armemberplugin.com/documentation/)
