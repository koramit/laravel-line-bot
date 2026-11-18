# Priority findings

Source review dated 2026-11-18. Implementation updates are recorded below. Integration coverage currently uses Laravel 13 and SQLite.

## P1 — Model creation fails with default mass-assignment protection

- Location: `src/HandleWebhook.php:38`, `src/LINEMessagingAPI.php:128`, `src/LINEMessagingAPI.php:142`, and both models.
- Neither model defines `$fillable` or `$guarded`, while the package uses `firstOrCreate()` and `create()`.
- Creating a new profile or outgoing log can throw `MassAssignmentException` unless the consuming app globally disables protection.
- Local model-filling checks reproduced the protection failure.
- Suggested fix: define explicit allowed fields and test creation with Laravel's default protection enabled.
- Status: Fixed. Explicit fillable lists added to both models. Integration tests cover profile creation/reuse and outgoing log creation with default protection enabled.

## P2 — Migration foreign-key types do not match

- Location: `src/database/migrations/2025_02_17_042120_create_line_user_profiles_table.php:15` and `:32`.
- The profile primary key uses `increments()` (32-bit), but the referencing column uses `unsignedBigInteger()` (64-bit).
- MySQL cannot create this foreign key with incompatible types.
- Suggested fix: use matching types and verify migration on the intended database. Account for existing installations when choosing the migration strategy.
- Status: Implemented. Fresh installations use matching 32-bit keys; the upgrade migration aligns existing log foreign keys. Migration preservation and foreign-key enforcement are tested on SQLite. MySQL and PostgreSQL have not been run.

## P3 — Member-leave event dispatch has a typo

- Location: `src/HandleWebhook.php:69`.
- `MemberLeft::dispathc()` should be `MemberLeft::dispatch()`.
- A member-leave event reaches an undefined method and fails.
- Suggested fix: correct the call and verify dispatch of supported event types.
- Status: Fixed. Dispatch spelling corrected; all supported webhook event types are covered by integration tests.

## P4 — Webhook acknowledgement precedes durable processing

- Location: `src/Http/Controllers/LINEWebhookController.php:13` and `src/HandleWebhook.php`.
- The controller returns success before deferred processing finishes. Processing failures occur after LINE has received success.
- The handler also has no deduplication by `webhookEventId`, so repeated deliveries can repeat application actions.
- Suggested fix: durably store incoming work before acknowledgement, then process with retry and deduplication. Keep reply-token timing in mind when choosing the processing flow.
- Status: Not fixed.

## P5 — Push retry keys do not protect the initial request

- Location: `src/LINEMessagingAPI.php:91`.
- The retry key is added only after selected errors, rather than on the first request. Connection-error retries do not add it.
- If LINE accepted the first push but the response was lost, retrying can send the message twice.
- The current endpoint check can also add retry keys to unsupported endpoints after an HTTP 500.
- Suggested fix: attach one stable key from the first attempt for supported endpoints, restrict retry policy by endpoint, and handle an already-accepted retry response appropriately.
- Reference: https://developers.line.biz/en/docs/messaging-api/retrying-api-request/
- Status: Not fixed.
