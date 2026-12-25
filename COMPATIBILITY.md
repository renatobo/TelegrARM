# TelegrARM compatibility status

## WordPress 7.2 and TelegrARM 1.2.0

Activation and admin entry checks passed. A queue smoke test intercepted HTTP and verified a 999-second retry and cancellation after a destination change. No live Telegram delivery was attempted. PHPUnit passed 62 tests with 119 assertions. Psalm 7.51.0 passed on PHP 8.6.1 with zero errors and 89 informational findings.

ARMember Premium 8.1.1 requires ARMember Lite and installs and activates it itself, so `Requires Plugins: armember-membership` is satisfied on Premium sites. The October assessment below predates that check: its "premium activation header issue" does not apply while Lite stays active.

## Historical ARMember assessment

Reviewed 2026-10-31; plugin **1.1.3**, local HEAD `5c64db1e6ac9f88f3f47510c025ec974e47b26b4`.

| Target | Source assessment |
| --- | --- |
| ARMember premium 8.0 + WordPress 7.1.4 | Conditional: premium activation header issue |
| ARMember Lite 6.2 + WordPress 7.1.4 | Source-compatible |

`arm_member_update_meta` (3 arguments) precedes `arm_record_activity` with `type=update_profile` in both editions. Registration emits `arm_after_new_user_notification` with a user object. These match the handlers. Premium-only activation is blocked by the Lite-only `Requires Plugins` header.

Validation: 57 tests / 103 assertions passed. PHP syntax checks passed under PHP 8.5.12. **No runtime test on WordPress 7.1.4 was performed.** Existing `Tested up to` headers remain unchanged.

Source archives: premium `armember_8.0.zip`; Lite `armember-membership_6.2.zip`. The originally supplied `armemberlite_6.2.zip` contains premium 8.0 and was not used as Lite evidence.
