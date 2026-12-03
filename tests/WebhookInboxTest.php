<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Koramit\LaravelLINEBot\Enums\LINEWebhookEventStatus;
use Koramit\LaravelLINEBot\Events\MessageReceived;
use Koramit\LaravelLINEBot\HandleWebhook;
use Koramit\LaravelLINEBot\Http\Controllers\LINEWebhookController;
use Koramit\LaravelLINEBot\Http\Middleware\VerifyLINEWebhook;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;
use Koramit\LaravelLINEBot\Models\LINEWebhookEvent;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class WebhookInboxTest extends TestCase
{
    public function test_signed_http_webhook_keeps_acknowledgement_when_deferred_listener_fails(): void
    {
        config(['line.bot_channel_secret' => 'test-secret']);
        Event::listen(MessageReceived::class, function () {
            throw new RuntimeException('Failure after acknowledgement');
        });
        $content = json_encode(['events' => [$this->event()]], JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $content, 'test-secret', true));

        $this->call('POST', '/line-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => $signature,
        ], $content)->assertNoContent();

        $stored = LINEWebhookEvent::firstOrFail();
        $this->assertSame(LINEWebhookEventStatus::FAILED, $stored->status);
        $this->assertStringContainsString('Failure after acknowledgement', $stored->last_error);
    }

    public function test_webhook_path_with_channel_secret_returns_not_found_even_with_a_valid_signature(): void
    {
        config(['line.bot_channel_secret' => 'test-secret']);
        $content = json_encode(['events' => [$this->event()]], JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $content, 'test-secret', true));

        $this->call('POST', '/line-webhook/test-secret', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => $signature,
        ], $content)->assertNotFound();

        $this->assertSame(0, LINEWebhookEvent::count());
    }

    public function test_new_webhook_path_rejects_a_missing_or_invalid_signature(): void
    {
        config(['line.bot_channel_secret' => 'test-secret']);

        $this->postJson('/line-webhook', ['events' => []])->assertNotFound();
        $this->call('POST', '/line-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LINE_SIGNATURE' => base64_encode(str_repeat('x', 32)),
        ], json_encode(['events' => []], JSON_THROW_ON_ERROR))->assertNotFound();
    }

    #[DataProvider('unconfiguredChannelSecrets')]
    public function test_middleware_rejects_an_unconfigured_secret_before_reading_the_body(?string $secret): void
    {
        config(['line.bot_channel_secret' => $secret]);
        $request = new class extends Request
        {
            public function getContent(bool $asResource = false): never
            {
                throw new LogicException('The middleware must reject the request before reading its body.');
            }
        };

        $this->expectException(NotFoundHttpException::class);
        (new VerifyLINEWebhook)->handle($request, function () {
            $this->fail('An unconfigured channel secret must stop the request.');
        });
    }

    public static function unconfiguredChannelSecrets(): array
    {
        return [
            'unset' => [null],
            'empty' => [''],
            'whitespace only' => [" \t"],
        ];
    }

    public function test_events_are_committed_before_acknowledgement_and_processed_later(): void
    {
        $handler = app(HandleWebhook::class);
        $payload = ['events' => [$this->event()]];
        $request = Request::create('/line-webhook', 'POST', $payload);
        $response = (new LINEWebhookController)($request, $handler);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(LINEWebhookEventStatus::PENDING, LINEWebhookEvent::firstOrFail()->status);
        $this->assertSame(LINEWebhookEventStatus::PENDING->value, DB::table('line_webhook_events')->value('status'));
        $this->assertSame('Hello', LINEWebhookEvent::firstOrFail()->payload['message']['text']);
        $this->assertSame(0, LINEBotChatLog::count());

        app(DeferredCallbackCollection::class)->invoke();

        $stored = LINEWebhookEvent::firstOrFail();
        $this->assertSame(LINEWebhookEventStatus::COMPLETED, $stored->status);
        $this->assertSame(LINEWebhookEventStatus::COMPLETED->value, DB::table('line_webhook_events')->value('status'));
        $this->assertSame(1, $stored->attempts);
        $this->assertNotNull($stored->completed_at);
        $this->assertNotNull($stored->chatLog->processed_at);
        $this->assertNull($stored->payload);
        $this->assertSame('Hello', $stored->chatLog->payload['message']['text']);
    }

    public function test_storage_failure_returns_an_error_instead_of_acknowledging(): void
    {
        Schema::drop('line_webhook_events');
        $this->withoutMiddleware(VerifyLINEWebhook::class)
            ->postJson('/line-webhook', ['events' => [$this->event()]])
            ->assertStatus(500);

        $this->assertSame(0, LINEBotChatLog::count());
        $this->assertCount(0, app(DeferredCallbackCollection::class));
    }

    public function test_batch_storage_is_atomic_when_one_event_is_invalid(): void
    {
        $this->withoutMiddleware(VerifyLINEWebhook::class)
            ->postJson('/line-webhook', ['events' => [$this->event(), ['type' => 'message']]])
            ->assertStatus(500);

        $this->assertSame(0, LINEWebhookEvent::count());
        $this->assertSame(0, LINEBotChatLog::count());
        $this->assertCount(0, app(DeferredCallbackCollection::class));
    }

    public function test_empty_webhook_is_acknowledged_without_creating_work(): void
    {
        $this->withoutMiddleware(VerifyLINEWebhook::class)
            ->postJson('/line-webhook', ['events' => []])->assertNoContent();
        $this->assertSame(0, LINEWebhookEvent::count());
    }

    public function test_completed_duplicate_deliveries_are_not_dispatched_again(): void
    {
        $calls = 0;
        Event::listen(MessageReceived::class, function () use (&$calls) {
            $calls++;
        });
        $event = $this->event();
        $handler = new HandleWebhook;
        $handler(['events' => [$event, $event]]);
        $event['deliveryContext']['isRedelivery'] = true;
        $handler(['events' => [$event]]);

        $this->assertSame(1, $calls);
        $this->assertSame(1, LINEWebhookEvent::count());
        $this->assertSame(1, LINEBotChatLog::count());
        $this->assertSame(1, LINEWebhookEvent::firstOrFail()->attempts);
        $this->assertNull(LINEWebhookEvent::firstOrFail()->payload);
        $this->assertFalse(LINEBotChatLog::firstOrFail()->payload['deliveryContext']['isRedelivery']);
    }

    public function test_database_enforces_unique_event_ids(): void
    {
        $event = $this->event();
        (new HandleWebhook)->store(['events' => [$event]]);
        $this->expectException(QueryException::class);
        LINEWebhookEvent::create(['webhook_event_id' => $event['webhookEventId'], 'payload' => $event]);
    }

    public function test_failed_listener_is_retryable_and_reuses_its_chat_log(): void
    {
        $logIds = [];
        Event::listen(MessageReceived::class, function ($event) use (&$logIds) {
            $logIds[] = $event->log->id;
            if (count($logIds) === 1) {
                throw new RuntimeException('Temporary listener failure');
            }
        });
        $handler = new HandleWebhook;
        [$id] = $handler->store(['events' => [$this->event()]]);
        try {
            $handler->process($id);
            $this->fail('The listener should fail on the first attempt.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Temporary listener failure', $exception->getMessage());
        }

        $stored = LINEWebhookEvent::findOrFail($id);
        $this->assertSame(LINEWebhookEventStatus::FAILED, $stored->status);
        $this->assertStringContainsString('Temporary listener failure', $stored->last_error);
        $this->assertNull($stored->chatLog->processed_at);
        $this->assertNull($stored->processing_token);
        $this->assertSame('Hello', $stored->payload['message']['text']);

        $this->assertTrue($handler->process($id));
        $this->assertFalse($handler->process($id));
        $this->assertSame([$logIds[0], $logIds[0]], $logIds);
        $this->assertSame(1, LINEBotChatLog::count());
        $this->assertSame(LINEWebhookEventStatus::COMPLETED, $stored->fresh()->status);
        $this->assertSame(2, $stored->fresh()->attempts);
        $this->assertNull($stored->fresh()->last_error);
        $this->assertNull($stored->fresh()->payload);
    }

    public function test_payload_migration_clears_completed_records_and_blocks_rollback_while_cleared(): void
    {
        $migration = $this->clearCompletedPayloadsMigration();
        $migration->down();
        $completed = $this->event();
        $pending = $this->event();
        DB::table('line_webhook_events')->insert([
            ['webhook_event_id' => $completed['webhookEventId'], 'payload' => json_encode($completed), 'status' => LINEWebhookEventStatus::COMPLETED->value],
            ['webhook_event_id' => $pending['webhookEventId'], 'payload' => json_encode($pending), 'status' => LINEWebhookEventStatus::PENDING->value],
        ]);

        $migration->up();

        $this->assertNull(LINEWebhookEvent::where('webhook_event_id', $completed['webhookEventId'])->value('payload'));
        $this->assertSame($pending, LINEWebhookEvent::where('webhook_event_id', $pending['webhookEventId'])->firstOrFail()->payload);
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_a_deferred_failure_does_not_prevent_other_events_from_processing(): void
    {
        $first = $this->event();
        $second = $this->event();
        Event::listen(MessageReceived::class, function ($event) use ($first) {
            if ($event->dto->webhookEventId === $first['webhookEventId']) {
                throw new RuntimeException('First event failed');
            }
        });
        $request = Request::create('/', 'POST', ['events' => [$first, $second]]);
        $response = (new LINEWebhookController)($request, new HandleWebhook);
        $this->assertSame(204, $response->getStatusCode());
        app(DeferredCallbackCollection::class)->invoke();

        $this->assertSame([LINEWebhookEventStatus::FAILED, LINEWebhookEventStatus::COMPLETED], LINEWebhookEvent::orderBy('id')->pluck('status')->all());
    }

    public function test_an_active_claim_blocks_another_processing_attempt(): void
    {
        $handler = new HandleWebhook;
        [$id] = $handler->store(['events' => [$this->event()]]);
        $calls = 0;
        Event::listen(MessageReceived::class, function () use ($handler, $id, &$calls) {
            $calls++;
            $this->assertFalse($handler->process($id));
        });

        $this->assertTrue($handler->process($id));
        $this->assertSame(1, $calls);
        $this->assertSame(1, LINEWebhookEvent::findOrFail($id)->attempts);
    }

    public function test_an_expired_attempt_cannot_complete_a_newer_claim(): void
    {
        $handler = new HandleWebhook;
        [$id] = $handler->store(['events' => [$this->event()]]);
        Event::listen(MessageReceived::class, function () use ($id) {
            // Simulate another worker taking over after this attempt's lease expired.
            LINEWebhookEvent::whereKey($id)->update(['processing_token' => 'new-owner']);
        });

        $this->assertFalse($handler->process($id));
        $stored = LINEWebhookEvent::findOrFail($id);
        $this->assertSame(LINEWebhookEventStatus::PROCESSING, $stored->status);
        $this->assertSame('new-owner', $stored->processing_token);
        $this->assertNull($stored->completed_at);
        $this->assertNull($stored->chatLog->processed_at);
    }

    public function test_an_expired_attempt_cannot_mark_a_newer_claim_as_failed(): void
    {
        $handler = new HandleWebhook;
        [$id] = $handler->store(['events' => [$this->event()]]);
        Event::listen(MessageReceived::class, function () use ($id) {
            LINEWebhookEvent::whereKey($id)->update(['processing_token' => 'new-owner']);
            throw new RuntimeException('Old attempt failed');
        });

        try {
            $handler->process($id);
            $this->fail('Expected the listener to fail.');
        } catch (RuntimeException) {
            $stored = LINEWebhookEvent::findOrFail($id);
            $this->assertSame(LINEWebhookEventStatus::PROCESSING, $stored->status);
            $this->assertSame('new-owner', $stored->processing_token);
            $this->assertNull($stored->last_error);
        }
    }

    public function test_unknown_event_types_remain_stored_for_later_recovery(): void
    {
        $event = $this->event(type: 'future-event-type');
        $handler = new HandleWebhook;
        [$id] = $handler->store(['events' => [$event]]);
        try {
            $handler->process($id);
            $this->fail('Expected an unsupported event type to fail.');
        } catch (\UnhandledMatchError) {
            $this->assertSame(LINEWebhookEventStatus::FAILED, LINEWebhookEvent::findOrFail($id)->status);
            $this->assertSame($event, LINEWebhookEvent::findOrFail($id)->payload);
        }
    }

    public function test_processing_inside_an_outer_transaction_is_rejected(): void
    {
        $handler = new HandleWebhook;
        [$id] = $handler->store(['events' => [$this->event()]]);
        DB::beginTransaction();
        try {
            $handler->process($id);
            $this->fail('Expected processing to reject the outer transaction.');
        } catch (LogicException) {
            $this->assertSame(LINEWebhookEventStatus::PENDING, LINEWebhookEvent::findOrFail($id)->status);
        } finally {
            DB::rollBack();
        }
    }

    public function test_retry_command_processes_pending_failed_and_expired_work_without_a_queue(): void
    {
        $handler = new HandleWebhook;
        $ids = $handler->store(['events' => array_map(fn () => $this->event(), range(1, 5))]);
        LINEWebhookEvent::whereKey($ids[1])->update(['status' => LINEWebhookEventStatus::FAILED, 'attempts' => 1]);
        LINEWebhookEvent::whereKey($ids[2])->update([
            'status' => LINEWebhookEventStatus::PROCESSING, 'processing_token' => 'dead-process',
            'claimed_at' => now()->subSeconds(301), 'attempts' => 1,
        ]);
        LINEWebhookEvent::whereKey($ids[3])->update([
            'status' => LINEWebhookEventStatus::PROCESSING, 'processing_token' => 'active-process', 'claimed_at' => now(),
        ]);
        $handler->process($ids[4]);
        // If the package accidentally dispatches a queued job, this connection fails.
        config(['queue.default' => 'unconfigured-queue']);

        $this->artisan('line:retry-webhooks')->expectsOutput('Completed: 3; failed: 0.')->assertSuccessful();
        $this->assertSame(
            [LINEWebhookEventStatus::COMPLETED, LINEWebhookEventStatus::COMPLETED, LINEWebhookEventStatus::COMPLETED, LINEWebhookEventStatus::PROCESSING, LINEWebhookEventStatus::COMPLETED],
            LINEWebhookEvent::orderBy('id')->pluck('status')->all(),
        );
        $this->assertSame([1, 2, 2, 0, 1], LINEWebhookEvent::orderBy('id')->pluck('attempts')->all());
        $this->assertSame('active-process', LINEWebhookEvent::findOrFail($ids[3])->processing_token);
    }

    public function test_retry_command_continues_after_failure_and_returns_a_failure_status(): void
    {
        $events = [$this->event(), $this->event()];
        (new HandleWebhook)->store(['events' => $events]);
        Event::listen(MessageReceived::class, function ($event) use ($events) {
            if ($event->dto->webhookEventId === $events[0]['webhookEventId']) {
                throw new RuntimeException('Retry failed');
            }
        });

        $this->artisan('line:retry-webhooks')->assertExitCode(1);
        $this->assertSame([LINEWebhookEventStatus::FAILED, LINEWebhookEventStatus::COMPLETED], LINEWebhookEvent::orderBy('id')->pluck('status')->all());
        $this->assertSame([1, 1], LINEWebhookEvent::orderBy('id')->pluck('attempts')->all());
    }

    public function test_retry_command_respects_its_batch_limit(): void
    {
        (new HandleWebhook)->store(['events' => [$this->event(), $this->event()]]);
        $this->artisan('line:retry-webhooks', ['--limit' => 1])->assertSuccessful();
        $this->assertSame([LINEWebhookEventStatus::COMPLETED, LINEWebhookEventStatus::PENDING], LINEWebhookEvent::orderBy('id')->pluck('status')->all());
    }

    public function test_retry_command_rejects_invalid_limits_and_handles_empty_inbox(): void
    {
        $this->artisan('line:retry-webhooks', ['--limit' => 0])->assertExitCode(2);
        $this->artisan('line:retry-webhooks')->expectsOutput('Completed: 0; failed: 0.')->assertSuccessful();
    }
}
