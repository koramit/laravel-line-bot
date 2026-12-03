# Laravel LINE bot

## Installation
`composer require koramit/laravel-line-bot`

`php artisan vendor:publish --provider="Koramit\LaravelLINEBot\LINEBotServiceProvider"`

`php artisan migrate`

```aiignore
# .env required configs
LINE_BOT_BASIC_ID=
LINE_BOT_CHANNEL_ID=
LINE_BOT_CHANNEL_SECRET=
LINE_BOT_CHANNEL_ACCESS_TOKEN=

# .env optional configs
LINE_BOT_VERIFY_CODE_LENGTH=4
LINE_BOT_PUSH_ENDPOINT=https://api.line.me/v2/bot/message/push
LINE_BOT_REPLY_ENDPOINT=https://api.line.me/v2/bot/message/reply
LINE_BOT_LOADING_ANIMATION_ENDPOINT=https://api.line.me/v2/bot/chat/loading/start
LINE_BOT_GET_USER_PROFILE_ENDPOINT=https://api.line.me/v2/bot/profile/
LINE_VALIDATE_MESSAGE_OBJECT_ENDPOINT=https://api.line.me/v2/bot/message/validate/push
LINE_API_TIMEOUT_SECONDS=12
LINE_API_CONNECT_TIMEOUT_SECONDS=4
LINE_API_RETRY_TIMES=3
LINE_API_RETRY_DELAY_MILLISECONDS=500
LINE_WEBHOOK_PROCESSING_TIMEOUT_SECONDS=300
```

## Upgrading existing installations

Publish the new migration without overwriting your existing migrations, then run it:

```sh
php artisan vendor:publish --provider="Koramit\LaravelLINEBot\LINEBotServiceProvider"
php artisan migrate
```

The `allow_webhooks_without_user_profiles` migration makes the chat log's profile
relationship optional and adds `source_type`, `group_id`, and `room_id`. It also
aligns the profile foreign key with the package's 32-bit profile primary key.
Existing logs are preserved; their new conversation fields remain null.
Rollback refuses to make the profile required while logs without a profile exist.

Migrations that reference `users` create `user_id` with the same integer type as
`users.id`, so they work whether the users table uses `id()` (unsigned bigint)
or `increments()` (unsigned int). MySQL and MariaDB reject a foreign key whose
type differs from the referenced key. A non-integer `users.id` is not supported.
v0.6.0's `add_line_account_verification_limits` migration always used a bigint
`user_id`; if it failed on MySQL or MariaDB, undo its partial changes before
migrating again, because those databases do not roll back schema changes.

The `create_line_webhook_events_table` migration adds the incoming event inbox.
Publish and run this migration before enabling the updated webhook handler.
The inbox starts tracking new deliveries; existing chat logs are not backfilled.

The `expand_line_user_profile_verify_code_column` migration widens `verify_code`
to a nullable `varchar(12)` for existing installations. It refuses to change the
column if an existing code exceeds 12 characters. Publish and run it before
generating codes longer than the old column allowed. Existing codes and profile
links are preserved. Its rollback intentionally retains the wider column to
avoid truncating codes; earlier package versions can still use that column.

The `add_line_account_verification_limits` migration adds code expiration, a
unique code index, and a table for failed attempts. It clears previously stored
codes because their issue times are unknown. Existing account links are preserved.
Users with pending codes can request a fresh one from the bot after the upgrade.
Rollback clears any outstanding codes before removing expiration.

The `clear_completed_line_webhook_payloads` migration makes the inbox `payload`
nullable and clears it from records that have already completed. The chat log
keeps each event's payload, so no event content is lost. Rollback refuses to
make the payload required while cleared records exist.

## Account verification

An identified LINE webhook issues a code for an unverified LINE profile when it
has no active code. Codes are valid for **10 minutes** from issuance. Subsequent
webhooks reuse the active code until it expires. To deliver a code, the host
app's listener checks `$event->profile?->hasPendingVerifyCode()` and sends
`$event->profile->verify_code` in a direct chat. After expiry, the user can ask
the bot for a fresh code. For issuance outside the webhook handler, call
`$profile->ensurePendingVerifyCode()` on a saved profile and use the returned
profile.

The user enters the code in the signed-in host app. Pass the authenticated
account's ID to `(new VerifyUser)($code, $userId)` outside any surrounding
database transaction so failed attempts can commit. On success it consumes the
code and atomically replaces the account's previous LINE link, if any.

The package records failed submissions per app account. After **five failures
in a rolling 15-minute window**, further attempts are blocked until the oldest
failure leaves the window. A successful link leaves recent failures in that
window. `InvalidLINEBotVerifyCode` indicates an invalid, expired, or used code.
Catch its subclass `LINEVerificationAttemptLimitExceeded` first to handle the
limit and read `retryAfterSeconds`.

### Verification-code length

Use `LINE_BOT_VERIFY_CODE_LENGTH` (Laravel config key
`line.bot_verify_code_length`) to choose 4–12 digits in new codes.
The default is four digits. Lengths outside this range throw
`InvalidArgumentException` before replacing a code. For example:

```dotenv
LINE_BOT_VERIFY_CODE_LENGTH=6
```

The database column has a fixed storage capacity of 12 characters, independent
of the generated digit count. Changing from four to six digits therefore does not
require another column resize once the expansion migration has run. Active codes
keep their original value and length until they expire or are used. The package
reads the length from `line.bot_verify_code_length`.

## Webhooks and optional profiles

Set the LINE Developers Console webhook URL to `https://your-app.example/line-webhook`.
The channel secret is not part of this URL. Requests are authenticated with LINE's
`X-Line-Signature` header, calculated over the raw request body using
`LINE_BOT_CHANNEL_SECRET`.

For existing installations, the previous
`/line-webhook/{channel-secret}` URL remains available as a compatibility route
during this transition. Update the URL in the LINE Developers Console and verify
that webhook deliveries succeed before removing the old route in a future major
release. Both URLs require a valid body signature. Rotate the channel secret if
the previous URL was exposed in access logs or monitoring. This route change does
not add a queue requirement: the inbox is stored before acknowledgement and
events continue through Laravel's deferred callbacks in the same PHP process.

Every webhook event exposes `$dto`, `$profile`, and `$log`. **The event's `$profile`
can now be null.** Update existing listeners to check it before accessing profile
fields or linking an application user. LINE can omit the source user ID, including
in direct chats when profile-access consent is unavailable.

When a user ID exists, the package creates or reuses a `LINEUserProfile` without
requiring friendship or a successful profile fetch. Its `line_user_id` stays
required, while its `profile` data can be null. `updateProfile()` only replaces
stored data after a successful response containing the matching user ID and a
display name. Failed or invalid responses preserve existing data; connection
exceptions still propagate to the caller.

When the user ID is missing, the package logs and dispatches the event without
creating a profile or verification code. The log retains the raw event payload
and conversation identity. `$dto->groupId` and `$dto->roomId` identify group and
multi-person chats separately from a user.
For an `unsend` event, `$dto->unsendMessageId` holds the ID of the message the
user unsent; it is null for every other event type.

For example, a listener can reply without requiring a profile:

```php
use Koramit\LaravelLINEBot\Events\MessageReceived;
use Koramit\LaravelLINEBot\LINEMessageObject;
use Koramit\LaravelLINEBot\LINEMessagingAPI;

public function handle(MessageReceived $event): void
{
    if ($event->dto->isReadyToReply && $event->dto->replyToken !== null) {
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello!');
        $response = $api->reply($event->dto->replyToken, $message);
        $api->logReply($event->dto->webhookEventId, $event->profile, $message, $response);
    }

    if ($event->profile === null) {
        return;
    }

    // Operations requiring an identifiable user can use $event->profile here.
}
```

`replyOrPush()` falls back to the group ID or room ID for those conversations.
For a direct chat without a user ID, it returns the failed reply response instead
of attempting a push without a recipient.

Responses from `reply()`, `push()`, and `replyOrPush()` include `sendingMethod`
(`LINEEventType::REPLY` or `LINEEventType::PUSH`). `logReplyOrPush()` uses that
response field to write one log for the actual sending method, including failed
sends. Both reply and push logs written through `logReplyOrPush()` store the
supplied webhook event ID. Logging remains correct if other requests run before
logging or if a different API client instance writes the log.

If you construct a response DTO manually, use `logReply()` or `logPush()`
explicitly, or pass `sendingMethod` to its constructor. `logReplyOrPush()` throws
`InvalidArgumentException` before writing a log when the response has no valid
reply/push sending method. No database migration is needed for this logging fix.

## Durable webhooks without a queue worker

The webhook endpoint stores the entire batch in `line_webhook_events` in a
database transaction before returning HTTP 204. If storage fails, the endpoint
returns an error. Enable [LINE webhook redelivery](https://developers.line.biz/en/docs/messaging-api/receiving-messages/#redeliver-a-webhook-that-failed-to-be-received)
so LINE can retry failed deliveries.

After acknowledgement, Laravel's `defer()` processes each stored event in the
same PHP process. No queue connection or worker is required by the package.
The host must retain Laravel's `InvokeDeferredCallbacks` middleware. Prompt
response delivery also depends on the hosting server's response flushing and
buffering behavior; deferred work still occupies the PHP worker until it finishes.

Each inbox record stores its payload, status (`pending`, `processing`, `completed`,
or `failed`), attempt count, last error, completion time, and chat log ID.
Completing an event clears its inbox payload, because the chat log already keeps
the event; pending, processing, and failed records keep theirs for retries.
Completed records are kept so their `webhook_event_id` can detect redelivery.
Status is stored as an unsigned tiny integer and cast to `LINEWebhookEventStatus`:
`PENDING = 1`, `PROCESSING = 2`, `COMPLETED = 3`, and `FAILED = 4`.
A unique `webhook_event_id` prevents duplicate inbox records. Completed events
are skipped on redelivery. Failed events can be attempted again, and retries
reuse their original incoming chat log. Each deferred callback runs independently,
so one failed event does not prevent the others in that request from being tried.

Failures are reported through Laravel's exception handler. If the PHP process
stops before finishing, the record remains pending or processing. Run the recovery
command manually:

```sh
php artisan line:retry-webhooks
php artisan line:retry-webhooks --limit=50
```

The command attempts up to 100 pending, failed, or expired processing records by
default. It skips completed records and active claims, continues after individual
failures, and returns a nonzero exit code if any attempt fails. Each selected
record is attempted once per command run. Failed records remain available for the
next run; there is no automatic retry limit.

For automatic recovery, add this to the host application's `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('line:retry-webhooks')->everyMinute()->withoutOverlapping();
```

The host must run Laravel's scheduler for that schedule to execute. Without a
scheduler or manual command run, interrupted work stays stored until another
delivery of the same event triggers an attempt.

Claims expire after `LINE_WEBHOOK_PROCESSING_TIMEOUT_SECONDS` (default 300 seconds).
Set this **longer than the maximum duration of an entire processing attempt**,
including its synchronous listeners. Before expiry, an atomic database claim
prevents another attempt from processing the same event. After expiry, recovery
assumes the old attempt has stopped. If it is actually still running, listener
actions can overlap; the old attempt cannot overwrite the newer claim's status.

Event completion means the event was dispatched and its synchronous listeners
returned successfully. If the host chooses queued listeners, their execution and
retry remain the host's responsibility. Custom calls to `HandleWebhook::process()`
or `HandleWebhook::__invoke()` must run outside an existing database transaction
so synchronous listener failures can be observed before marking completion.

Listeners must tolerate repeated attempts. A listener may perform an action and
then throw, or the process may stop before completion is recorded. Use the stable
`$event->dto->webhookEventId` to prevent duplicate application actions; the inbox
does not guarantee that each external side effect occurs exactly once. Delayed
recovery also does not renew the original reply token. Check [LINE's reply-token
restrictions](https://developers.line.biz/en/reference/messaging-api/nojs/#send-reply-message)
and account for expired or already-used tokens when handling recovered events.

## Laravel notifications

To send LINE push messages through [Laravel Notifications](https://laravel.com/docs/11.x/notifications#custom-channels),
return `LINEChannel::class` from `via()` and build a `LINEMessageObject` in
`toLine()`.

```php
namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Koramit\LaravelLINEBot\Channels\LINEChannel;
use Koramit\LaravelLINEBot\LINEMessageObject;

class OrderShipped extends Notification
{
    public function via(object $notifiable): array
    {
        return [LINEChannel::class];
    }

    public function toLine(object $notifiable): LINEMessageObject
    {
        return (new LINEMessageObject)->text('Your order has shipped.');
    }
}
```

On your `User` model, use Laravel's `Notifiable` trait and define
`routeNotificationForLine()`. This example looks up the current verified link
created through [account verification](#account-verification) and excludes users
who unfollowed the bot.

```php
use Illuminate\Notifications\Notification;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;

public function routeNotificationForLine(Notification $notification): ?string
{
    if (! $this->exists) {
        return null;
    }

    return LINEUserProfile::query()
        ->where('user_id', $this->getKey())
        ->whereNotNull('verified_at')
        ->whereNull('unfollowed_at')
        ->value('line_user_id');
}
```

```php
use App\Notifications\OrderShipped;
use Illuminate\Support\Facades\Notification;

$user->notify(new OrderShipped);

// Send to a known LINE recipient without a local User model.
Notification::route('line', $lineRecipientId)->notify(new OrderShipped);
```

The route accepts one LINE user, group, or room ID per send. A `null` route
skips the API call. Laravel may still emit `NotificationSent` with a `null`
response when the channel skips a send. For an accepted push, the event's
`response` is a `LINEMessagingAPIResponseDto`. If your application needs chat
logs for notification pushes, record them explicitly.

`notify()` runs in the current process by default. To send in the background,
implement `ShouldQueue`, use the `Queueable` trait, and run a worker for your
asynchronous queue connection. Laravel resolves the route and builds the message
when the job runs. Use `notifyNow()` to send immediately. Incoming webhook
processing continues to use [deferred callbacks](#durable-webhooks-without-a-queue-worker).

If LINE returns a response that `isAccepted()` rejects, the channel throws
`LINENotificationFailedException`, which exposes the API response in `$response`.
Transport errors throw `LINEMessagingAPIRequestException`, the parent exception.
A retry of the entire notification job starts a new push with a new retry key.
See [push request retries](#push-request-retries) for the scope of the API retry key.

## Push request retries

Every `push()` call generates a UUID and sends it as `X-Line-Retry-Key` on the
first attempt. Automatic retries reuse the same key, recipient, and message body.
Only push requests automatically retry connection failures and HTTP 5xx responses.
`LINE_API_RETRY_TIMES` controls the maximum number of attempts, including the
initial attempt; `LINE_API_RETRY_DELAY_MILLISECONDS` controls the retry delay.
Reply, loading-animation, and validation requests make one attempt without a
retry key. HTTP 4xx responses, including 429, are not automatically retried.

LINE returns HTTP 409 with `X-Line-Accepted-Request-Id` when it has already accepted
the request. This stops retries. The response DTO keeps the actual HTTP status,
raw body, parsed data, and both request IDs:

```php
$response = (new LINEMessagingAPI)->push($lineUserId, $message);

if ($response->isAccepted()) {
    // LINE accepted the request: HTTP 2xx, or HTTP 409 with an accepted request ID.
}

$response->lineRequestId;         // ID of the current HTTP request.
$response->lineAcceptedRequestId; // ID of the originally accepted request, if supplied.
```

`logPush()` stores the accepted request ID when available and retains the actual
HTTP status. Acceptance does not guarantee that the recipient received a message.
See [LINE's retry documentation](https://developers.line.biz/en/docs/messaging-api/retrying-api-request/).

Each separate `push()` call generates a new key. This protection covers automatic
HTTP retries within that call; re-running a listener that calls `push()` again
still requires application-level protection against repeated actions.

After exhausted connection retries, the client throws `LINEMessagingAPIRequestException`.
HTTP errors return a response DTO. Non-array or non-JSON response data is normalized
to an empty array, while the HTTP status and raw response body remain available.

## Tests

```sh
composer install
composer test
```

Integration tests use Laravel Testbench and an in-memory SQLite database. They
cover profile handling, storage before acknowledgement, duplicate delivery,
deferred failures, retry recovery, claim ownership, and outgoing HTTP retry behavior.
