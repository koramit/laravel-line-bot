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
LINE_API_RETRY_DELAY_MILLISECONDS=200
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

## Webhooks and optional profiles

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

## Tests

```sh
composer install
composer test
```

Integration tests use Laravel Testbench and an in-memory SQLite database.
