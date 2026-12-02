<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Koramit\LaravelLINEBot\DTOs\LINEEventDto;
use Koramit\LaravelLINEBot\Exceptions\LINEMessagingAPIRequestException;
use Koramit\LaravelLINEBot\LINEMessageObject;
use Koramit\LaravelLINEBot\LINEMessagingAPI;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;

class MessagingAPIRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['line.api_retry_times' => 3, 'line.api_retry_delay_milliseconds' => 0]);
        Http::preventStrayRequests();
    }

    public function test_push_sends_one_uuid_from_the_first_attempt_and_reuses_it_for_server_errors(): void
    {
        config(['line.bot_push_endpoint' => 'https://example.test/custom-push']);
        Http::fakeSequence()->push([], 500)->push([], 503)->push([], 200);
        $message = (new LINEMessageObject)->text('Order confirmed');

        $response = (new LINEMessagingAPI)->push('Urecipient', $message, true);

        $this->assertTrue($response->isAccepted());
        Http::assertSentCount(3);
        $requests = Http::recorded()->map(fn ($pair) => $pair[0])->all();
        $key = $requests[0]->header('X-Line-Retry-Key')[0];
        $this->assertTrue(Str::isUuid($key));
        foreach ($requests as $request) {
            $this->assertSame([$key], $request->header('X-Line-Retry-Key'));
            $this->assertSame([
                'to' => 'Urecipient',
                'messages' => $message->get(),
                'notificationDisabled' => true,
            ], $request->data());
        }
    }

    public function test_lost_response_is_retried_with_the_original_uuid(): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return count($requests) === 1
                ? Http::failedConnection('Response lost')($request)
                : Http::response([], 200);
        });

        $response = (new LINEMessagingAPI)->push('Urecipient', (new LINEMessageObject)->text('Hello'));

        $this->assertTrue($response->isAccepted());
        $this->assertCount(2, $requests);
        $this->assertTrue(Str::isUuid($requests[0]->header('X-Line-Retry-Key')[0]));
        $this->assertSame($requests[0]->header('X-Line-Retry-Key'), $requests[1]->header('X-Line-Retry-Key'));
        $this->assertSame($requests[0]->data(), $requests[1]->data());
    }

    public function test_separate_push_calls_get_different_uuids(): void
    {
        Http::fake(['*' => Http::response([], 200)]);
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello');
        $api->push('Urecipient', $message);
        $api->push('Urecipient', $message);

        $requests = Http::recorded()->map(fn ($pair) => $pair[0])->all();
        $this->assertNotSame($requests[0]->header('X-Line-Retry-Key'), $requests[1]->header('X-Line-Retry-Key'));
    }

    public function test_already_accepted_retry_stops_and_preserves_both_request_ids_and_message_data(): void
    {
        $requestId = (string) Str::uuid();
        $acceptedId = (string) Str::uuid();
        $data = [
            'message' => 'The retry key is already accepted',
            'sentMessages' => [['id' => '123', 'quoteToken' => 'quote-token']],
        ];
        Http::fakeSequence()->push([], 500)->push($data, 409, [
            'X-Line-Request-Id' => $requestId,
            'X-Line-Accepted-Request-Id' => $acceptedId,
        ])->push([], 200);
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello');

        $response = $api->push('Urecipient', $message);

        Http::assertSentCount(2);
        $this->assertSame(409, $response->status);
        $this->assertTrue($response->isAccepted());
        $this->assertSame($requestId, $response->lineRequestId);
        $this->assertSame($acceptedId, $response->lineAcceptedRequestId);
        $this->assertSame($data, $response->data);

        $api->logPush(null, $message, $response);
        $log = LINEBotChatLog::firstOrFail();
        $this->assertNull($log->webhook_event_id);
        $this->assertSame($acceptedId, $log->request_id);
        $this->assertSame(409, $log->request_status);
        $this->assertSame($data['sentMessages'][0], $log->payload[0]['sentMessage']);
    }

    public function test_already_accepted_response_without_message_details_is_not_logged_as_an_error(): void
    {
        Http::fake(['*' => Http::response(['message' => 'The retry key is already accepted'], 409, [
            'X-Line-Accepted-Request-Id' => (string) Str::uuid(),
        ])]);
        $api = new LINEMessagingAPI;
        $message = (new LINEMessageObject)->text('Hello');
        $response = $api->push('Urecipient', $message);
        $api->logPush(null, $message, $response);

        $this->assertTrue($response->isAccepted());
        $this->assertSame($message->get(), LINEBotChatLog::firstOrFail()->payload->getArrayCopy());
    }

    public function test_client_errors_are_not_retried_and_bare_conflicts_are_not_accepted(): void
    {
        $statuses = [400, 401, 403, 404, 409, 429];
        $sequence = Http::fakeSequence();
        foreach ($statuses as $status) {
            $sequence->push(['message' => 'Request failed'], $status);
        }
        foreach ($statuses as $index => $status) {
            $response = (new LINEMessagingAPI)->push('Urecipient', new LINEMessageObject);

            Http::assertSentCount($index + 1);
            $this->assertSame($status, $response->status);
            $this->assertFalse($response->isAccepted());
            $this->assertNull($response->lineAcceptedRequestId);
        }
    }

    public function test_unsupported_endpoints_are_not_retried_and_have_no_retry_key(): void
    {
        foreach (['reply', 'loading', 'validation'] as $operation) {
            Http::fake(['*' => Http::response(['message' => 'Server error'], 500)]);
            $api = new LINEMessagingAPI;
            $message = new LINEMessageObject;
            match ($operation) {
                'reply' => $api->reply('reply-token', $message),
                'loading' => $api->loadingAnimationStart('Urecipient'),
                'validation' => $api->validateMessageObject($message),
            };

            Http::assertSentCount(1);
            Http::assertSent(fn (Request $request) => ! $request->hasHeader('X-Line-Retry-Key'));
        }
    }

    public function test_reply_connection_failure_is_not_retried(): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return Http::failedConnection('Reply response lost')($request);
        });

        try {
            (new LINEMessagingAPI)->reply('reply-token', new LINEMessageObject);
            $this->fail('Expected a connection failure.');
        } catch (LINEMessagingAPIRequestException $exception) {
            $this->assertStringContainsString('Reply response lost', $exception->getMessage());
        }
        $this->assertCount(1, $requests);
        $this->assertFalse($requests[0]->hasHeader('X-Line-Retry-Key'));
    }

    public function test_connection_retries_are_bounded_and_keep_the_same_uuid(): void
    {
        $keys = [];
        Http::fake(function (Request $request) use (&$keys) {
            $keys[] = $request->header('X-Line-Retry-Key');

            return Http::failedConnection('Push response lost')($request);
        });

        try {
            (new LINEMessagingAPI)->push('Urecipient', new LINEMessageObject);
            $this->fail('Expected a connection failure after exhausting retries.');
        } catch (LINEMessagingAPIRequestException $exception) {
            $this->assertStringContainsString('Push response lost', $exception->getMessage());
        }
        $this->assertCount(3, $keys);
        $this->assertTrue(Str::isUuid($keys[0][0]));
        $this->assertSame([$keys[0], $keys[0], $keys[0]], $keys);
    }

    public function test_server_error_retries_are_bounded_and_preserve_non_json_error_body(): void
    {
        Http::fake(['*' => Http::response('<html>Unavailable</html>', 503)]);
        $response = (new LINEMessagingAPI)->push('Urecipient', new LINEMessageObject);

        Http::assertSentCount(3);
        $this->assertSame(503, $response->status);
        $this->assertSame([], $response->data);
        $this->assertSame('<html>Unavailable</html>', $response->body);
        $this->assertFalse($response->isAccepted());
    }

    public function test_non_array_response_data_is_normalized_without_hiding_http_status(): void
    {
        config(['line.api_retry_times' => 1]);
        $bodies = ['', 'null', '"error"', '123', 'true'];
        $sequence = Http::fakeSequence();
        foreach ($bodies as $body) {
            $sequence->push($body, 500);
        }
        foreach ($bodies as $body) {
            $response = (new LINEMessagingAPI)->push('Urecipient', new LINEMessageObject);

            $this->assertSame(500, $response->status);
            $this->assertSame([], $response->data);
            $this->assertSame($body, $response->body);
        }
    }

    public function test_reply_fallback_adds_the_retry_key_only_to_push_attempts(): void
    {
        Http::fakeSequence()
            ->push(['message' => 'Invalid reply token'], 400)
            ->push([], 500)
            ->push([], 200);

        $response = (new LINEMessagingAPI)->replyOrPush(
            new LINEEventDto($this->event(['type' => 'user', 'userId' => 'Urecipient'])),
            (new LINEMessageObject)->text('Hello'),
        );

        $this->assertTrue($response->isAccepted());
        $requests = Http::recorded()->map(fn ($pair) => $pair[0])->all();
        $this->assertCount(3, $requests);
        $this->assertFalse($requests[0]->hasHeader('X-Line-Retry-Key'));
        $this->assertTrue(Str::isUuid($requests[1]->header('X-Line-Retry-Key')[0]));
        $this->assertSame($requests[1]->header('X-Line-Retry-Key'), $requests[2]->header('X-Line-Retry-Key'));
    }
}
