# Improvements

Source review dated 2026-11-18. These are recommendations; implementation decisions remain open.

## I1 — Strengthen account verification

- Locations: `src/Models/LINEUserProfile.php` and `src/VerifyUser.php`.
- Add expiration and attempt limits for verification codes.
- Make allocation safe against concurrent requests: the current availability check and save are separate operations.
- Bound generation attempts. Four-digit codes provide only 10,000 values, and exhausted pending codes can keep the generation loop running indefinitely.
- Use a transaction and appropriate concurrency protection when unlinking old profiles and linking the selected profile.
- Confirm how the consuming app authenticates users and limits verification attempts before defining the final policy.
- Status: Implemented. Pending codes expire after 10 minutes. The app account can make up to five failed submissions in a rolling 15-minute window. A unique index and bounded retries protect code allocation, and account-row and profile-row locks serialize consumption and relinking. The upgrade clears codes issued without expiry metadata and preserves account links. See the README for the signed-in host flow.
- Verification: SQLite regression suite and live PostgreSQL 15 and MariaDB 13 checks passed. Live checks included conflicting code allocation, concurrent redemption and relinking, and parallel submissions against the same account. Oracle MySQL remains unverified.

## I2 — Keep the channel secret out of the webhook URL

- Locations: `src/route.php` and `src/Http/Middleware/VerifyLINEWebhook.php`.
- A URL containing the secret can expose it through access logs and monitoring systems.
- Authenticate requests using the existing body signature and use `hash_equals()` for signature comparison.
- Plan a webhook URL transition for existing installations.
- Status: Implemented. `/line-webhook` authenticates with the raw-body HMAC signature and constant-time comparison. The middleware rejects requests when the configured channel secret is missing or blank. The previous secret-bearing path remains available during the documented transition. No queue worker is required.

## I3 — Add automated integration tests

- No test suite was found during the initial review. A Testbench/PHPUnit suite now covers profile creation, anonymous webhooks, supported event dispatch, profile-fetch failures, outgoing log creation, reply fallback, schema upgrades, durable webhook storage, duplicate delivery, deferred failures, recovery commands, and claim ownership on SQLite.
- Cover migration installation on the intended database, model creation, webhook dispatch, duplicate delivery, HTTP failures and retries, account linking, and message construction.
- Use HTTP fakes for API behavior and representative LINE event fixtures.
- The review included small local reproductions for mass-assignment protection and the leading-placeholder bug, but not full Laravel integration testing.
- Status: Implemented for the SQLite integration suite. Coverage includes migration upgrades, model creation, webhook dispatch and deduplication, HTTP failures and retries, account relinking, and message payload construction. I1 records live account verification checks on PostgreSQL and MariaDB. Live database coverage for webhook inbox processing and the chat log migration remains incomplete (P2 and P4).

## I4 — Provide and document a Laravel notification channel

- Status: Implemented. `LINEChannel` uses `toLine()` and the notifiable's `line` route to send through the existing push client. The README covers setup, linked recipients, on-demand delivery, queues, and failure handling alongside the webhook and account verification examples.

## Questions to resolve before affected fixes

1. Which database engines do the consuming applications use?
2. Group and multi-person conversation identity is now handled for incoming webhooks and reply fallback. Any broader group-specific behavior remains an application decision.

Routine fixes that do not depend on these answers can proceed separately.
