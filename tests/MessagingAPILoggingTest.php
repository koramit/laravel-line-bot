<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Koramit\LaravelLINEBot\DTOs\LINEEventDto;
use Koramit\LaravelLINEBot\DTOs\LINEMessagingAPIResponseDto;
use Koramit\LaravelLINEBot\Enums\LINEEventType;
use Koramit\LaravelLINEBot\LINEMessageObject;
use Koramit\LaravelLINEBot\LINEMessagingAPI;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;
use PHPUnit\Framework\Attributes\DataProvider;

class MessagingAPILoggingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['line.api_retry_times' => 1]);
        Http::preventStrayRequests();
    }

    public function test_successful_reply_creates_only_a_reply_log(): void
    {
        $requestId = (string) Str::uuid();
        Http::fake(['*' => Http::response([], 200, ['X-Line-Request-Id' => $requestId])]);
        $api = new LINEMessagingAPI;
        $dto = new LINEEventDto($this->event(['type' => 'user', 'userId' => 'Urecipient']));
        $message = (new LINEMessageObject)->text('Hello');

        $response = $api->replyOrPush($dto, $message);
        $api->logReplyOrPush($dto->webhookEventId, null, $message, $response);

        Http::assertSentCount(1);
        $this->assertSame(1, LINEBotChatLog::count());
        $log = LINEBotChatLog::firstOrFail();
        $this->assertSame(LINEEventType::REPLY, $log->type);
        $this->assertSame($dto->webhookEventId, $log->webhook_event_id);
        $this->assertSame($requestId, $log->request_id);
        $this->assertSame($message->get(), $log->payload->getArrayCopy());
    }

    #[DataProvider('pushStatuses')]
    public function test_fallback_push_creates_one_push_log_for_success_or_failure(int $status): void
    {
        $requestId = (string) Str::uuid();
        $acceptedId = (string) Str::uuid();
        $headers = ['X-Line-Request-Id' => $requestId];
        if ($status === 409) {
            $headers['X-Line-Accepted-Request-Id'] = $acceptedId;
        }
        Http::fakeSequence()
            ->push(['message' => 'Invalid reply token'], 400)
            ->push(['message' => 'Push response'], $status, $headers);
        $api = new LINEMessagingAPI;
        $dto = new LINEEventDto($this->event(['type' => 'user', 'userId' => 'Urecipient']));
        $message = (new LINEMessageObject)->text('Hello');

        $response = $api->replyOrPush($dto, $message);
        $api->logReplyOrPush($dto->webhookEventId, null, $message, $response);

        Http::assertSentCount(2);
        $this->assertSame(1, LINEBotChatLog::count());
        $log = LINEBotChatLog::firstOrFail();
        $this->assertSame(LINEEventType::PUSH, $log->type);
        $this->assertSame($dto->webhookEventId, $log->webhook_event_id);
        $this->assertSame($status, $log->request_status);
        $this->assertSame($status === 409 ? $acceptedId : $requestId, $log->request_id);
        $this->assertSame('Hello', $log->payload[0]['text']);
        if (! $response->isAccepted()) {
            $this->assertSame($response->data, $log->payload[1]['errors']);
        }
    }

    public static function pushStatuses(): array
    {
        return [
            'success' => [200],
            'client error' => [400],
            'already accepted' => [409],
            'server error' => [500],
        ];
    }

    public function test_direct_push_creates_only_a_push_log(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello');

        $response = $api->push('Urecipient', $message);
        $api->logReplyOrPush('event-id', null, $message, $response);

        $this->assertSame(1, LINEBotChatLog::count());
        $log = LINEBotChatLog::firstOrFail();
        $this->assertSame(LINEEventType::PUSH, $log->type);
        $this->assertSame('event-id', $log->webhook_event_id);
    }

    public function test_method_is_kept_with_each_response_when_clients_are_reused_or_replaced(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello');
        $reply = $api->reply('reply-token', $message);
        $push = $api->push('Urecipient', $message);

        (new LINEMessagingAPI)->logReplyOrPush('reply-event', null, $message, $reply);
        $api->logReplyOrPush('push-event', null, $message, $push);

        $this->assertSame([LINEEventType::REPLY, LINEEventType::PUSH], LINEBotChatLog::orderBy('id')->pluck('type')->all());
        $this->assertSame('reply-event', LINEBotChatLog::firstOrFail()->webhook_event_id);
    }

    public function test_failed_reply_without_a_fallback_recipient_is_logged_as_a_reply(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Invalid reply token'], 400)]);
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello');
        $dto = new LINEEventDto($this->event());

        $response = $api->replyOrPush($dto, $message);
        $api->logReplyOrPush($dto->webhookEventId, null, $message, $response);

        Http::assertSentCount(1);
        $this->assertSame(1, LINEBotChatLog::count());
        $log = LINEBotChatLog::firstOrFail();
        $this->assertSame(LINEEventType::REPLY, $log->type);
        $this->assertSame(400, $log->request_status);
        $this->assertSame(['message' => 'Invalid reply token'], $log->payload[1]['errors']);
    }

    public function test_response_without_a_sending_method_is_rejected_before_writing_a_log(): void
    {
        $response = new LINEMessagingAPIResponseDto(200, null, [], '{}');

        try {
            (new LINEMessagingAPI)->logReplyOrPush('event-id', null, new LINEMessageObject, $response);
            $this->fail('Expected an explicit sending method to be required.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, LINEBotChatLog::count());
        }
    }
}
