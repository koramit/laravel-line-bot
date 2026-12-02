# Concrete bugs

Source review dated 2026-11-18. Highest-priority bugs are tracked separately in `priority.md`.

## B1 — A placeholder at the start of textV2 fails

- Location: `src/LINEMessageObject.php:85`.
- Position `0` is treated as failure by `if (! $keyStartPos || ! $keyEndPos)`.
- Locally reproduced: `textV2('{emoji} hello', [new Emoji('p', 'e')])` throws `InvalidSubstitutionKeyException`.
- Suggested fix: compare search results with `=== false` and verify placeholders at the beginning and later positions.
- Status: Fixed. Strict false comparisons accept position zero. Regression tests cover leading, middle, trailing, standalone, Unicode-prefixed, and adjacent placeholders, plus malformed or mismatched placeholders.

## B2 — Fallback pushes are logged as replies

- Location: `src/LINEMessagingAPI.php:39` and `:154`.
- `reply()` sets `$lastCall` to `reply`, but `push()` never updates it.
- After reply-to-push fallback, `logReplyOrPush()` therefore records the push response as a reply. It also writes a reply log unconditionally, even when it subsequently writes a push log.
- Suggested fix: track the actual sending method explicitly and write the corresponding log once.
- Status: Fixed. Reply and push responses carry an explicit sending method. `logReplyOrPush()` writes exactly one corresponding log without relying on client state. Tests cover direct sends, fallback success/failure/accepted retries, missing fallback recipients, and delayed logging across reused or different client instances. Manually constructed responses without a sending method must use explicit logging methods or set the sending method.
- Follow-up: `logReplyOrPush()` now saves the supplied webhook event ID on push logs, including successful and failed fallback pushes. Standalone `logPush()` logs have a null webhook event ID.

## B3 — Verification-code length configuration is inconsistent

- Location: the migration's `verify_code` column and `src/Models/LINEUserProfile.php:85`.
- The migration reads `line.verify_code_length`, while generation reads `line.bot_verify_code_length`.
- Setting six-digit codes can leave a four-character database column, causing insertion failure or truncation depending on the database configuration.
- Suggested fix: use consistent configuration and provide a schema update for existing installations if needed.
- Status: Fixed. Code generation uses `line.bot_verify_code_length` with a four-digit fallback and accepts 4–12 digits. Fresh installations and an upgrade migration use a nullable `varchar(12)` independent of the configured digit count. The upgrade refuses to truncate existing codes longer than 12 characters. Existing codes and profile links are preserved; rollback retains the wider capacity to avoid truncation. Tests cover configured/default/boundary lengths, invalid lengths, preserved pending codes, upgrade data preservation, truncation protection, and compiled MySQL create/alter SQL. Runtime migration tests use SQLite; no MySQL/PostgreSQL server has been tested.

## B4 — Events without a source user ID cannot be stored

- Location: `src/DTOs/LINEEventDto.php`, `src/HandleWebhook.php:38`, and the profile migration.
- The DTO permits a null user ID, but processing always creates a profile with a required `line_user_id`.
- LINE group events can lack a source user ID. Direct-chat webhooks can also omit it without profile-access consent. Previously these events failed instead of reaching listeners.
- Suggested fix: decide whether group chats are supported, then model conversation identity separately from an optional user profile or explicitly handle unsupported events.
- Reference: https://developers.line.biz/en/reference/messaging-api
- Status: Fixed. Webhooks without user IDs are logged and dispatched with a nullable profile. Conversation type, group ID, and room ID are stored separately. Follow/unfollow handlers and outgoing log methods accept missing profiles; reply fallback uses the conversation recipient or skips a push when none is available. Covered by integration tests. See the README for migration and listener upgrade steps.

## B5 — Non-JSON API responses cause a type error

- Location: `src/LINEMessagingAPI.php`, response DTO construction, and `src/DTOs/LINEMessagingAPIResponseDto.php`.
- `$response->json()` can return null or another non-array value, but the DTO requires an array.
- An empty or HTML error response can trigger a `TypeError`, obscuring the HTTP failure. DTO construction occurs outside the request try/catch.
- Suggested fix: normalize or validate parsed response data while preserving HTTP status and raw response body.
- Status: Fixed alongside P5. Non-array parsed response data is normalized to an empty array; HTTP status and raw body remain intact. Tests cover exhausted HTML server errors and empty, null, string, numeric, and boolean response bodies.
