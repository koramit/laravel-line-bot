<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Koramit\LaravelLINEBot\DTOs\LINEEventDto;
use Koramit\LaravelLINEBot\DTOs\LINEMessagingAPIResponseDto;
use Koramit\LaravelLINEBot\Events;
use Koramit\LaravelLINEBot\HandleWebhook;
use Koramit\LaravelLINEBot\LINEBotServiceProvider;
use Koramit\LaravelLINEBot\LINEMessageObject;
use Koramit\LaravelLINEBot\LINEMessagingAPI;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;
use Orchestra\Testbench\TestCase;

class WebhookProfileTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LINEBotServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        Model::reguard();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });
        $this->initialMigration()->up();
        $this->upgradeMigration()->up();
    }

    private function initialMigration(): object
    {
        return require __DIR__.'/../src/database/migrations/2025_02_17_042120_create_line_user_profiles_table.php';
    }

    private function upgradeMigration(): object
    {
        return require __DIR__.'/../src/database/migrations/2026_11_18_000001_allow_webhooks_without_user_profiles.php';
    }

    private function event(array $source = ['type' => 'user'], string $type = 'message'): array
    {
        return [
            'type' => $type,
            'source' => $source,
            'timestamp' => 1700000000000,
            'webhookEventId' => '01FZ74A0TDDPYRVKNK77XKC3ZR',
            'deliveryContext' => ['isRedelivery' => false],
            'mode' => 'active',
            'replyToken' => 'reply-token',
            'message' => ['id' => '123', 'type' => 'text', 'text' => 'Hello'],
        ];
    }

    public function test_missing_user_ids_are_logged_separately_without_creating_profiles(): void
    {
        Event::fake([Events\MessageReceived::class]);

        $sources = [
            ['type' => 'user'],
            ['type' => 'group', 'groupId' => 'Cgroup'],
            ['type' => 'room', 'roomId' => 'Rroom'],
        ];
        (new HandleWebhook)(['events' => array_map(fn ($source) => $this->event($source), $sources)]);

        $this->assertSame(0, LINEUserProfile::count());
        $this->assertSame(3, LINEBotChatLog::count());
        foreach (LINEBotChatLog::orderBy('id')->get() as $index => $log) {
            $this->assertNull($log->line_user_profile_id);
            $this->assertNull($log->lineProfile);
            $this->assertNull($log->user_id);
            $this->assertSame($sources[$index]['type'], $log->source_type);
            $this->assertSame($sources[$index]['groupId'] ?? null, $log->group_id);
            $this->assertSame($sources[$index]['roomId'] ?? null, $log->room_id);
        }
        Event::assertDispatchedTimes(Events\MessageReceived::class, 3);
        Event::assertDispatched(Events\MessageReceived::class, fn ($event) => $event->profile === null && $event->log->exists);
    }

    public function test_identified_user_is_created_and_reused_with_default_protection(): void
    {
        Event::fake([Events\MessageReceived::class]);
        $payload = ['events' => [$this->event(['type' => 'user', 'userId' => 'Uknown'])]];

        (new HandleWebhook)($payload);
        $profile = LINEUserProfile::firstOrFail();
        $code = $profile->verify_code;
        $this->assertNotEmpty($code);
        $this->assertNull($profile->profile);
        (new HandleWebhook)($payload);

        $this->assertSame(1, LINEUserProfile::count());
        $this->assertSame($code, $profile->fresh()->verify_code);
        $this->assertSame(2, $profile->chatLogs()->count());
        Event::assertDispatched(Events\MessageReceived::class, fn ($event) => $event->profile->is($profile));
    }

    public function test_all_supported_webhook_events_accept_a_missing_profile(): void
    {
        $events = [
            'follow' => Events\UserFollowed::class,
            'unfollow' => Events\UserUnfollowed::class,
            'message' => Events\MessageReceived::class,
            'unsend' => Events\MessageUnsent::class,
            'join' => Events\BotJoined::class,
            'leave' => Events\BotWasKicked::class,
            'memberJoined' => Events\MemberJoined::class,
            'memberLeft' => Events\MemberLeft::class,
            'postback' => Events\PostbackReceived::class,
            'videoPlayComplete' => Events\VideoViewCompleted::class,
            'beacon' => Events\BeaconConnected::class,
            'accountLink' => Events\AccountLinked::class,
            'membership' => Events\MembershipUpdated::class,
        ];
        Event::fake(array_values($events));
        foreach ($events as $type => $class) {
            $event = $this->event(type: $type);
            $event['follow']['isUnblocked'] = true;
            (new HandleWebhook)(['events' => [$event]]);
            Event::assertDispatched($class, fn ($event) => $event->profile === null);
        }
        $this->assertSame(0, LINEUserProfile::count());
    }

    public function test_follow_and_unfollow_still_update_identified_profiles(): void
    {
        Event::fake([Events\UserFollowed::class, Events\UserUnfollowed::class]);
        $source = ['type' => 'user', 'userId' => 'Uknown'];
        (new HandleWebhook)(['events' => [$this->event($source, 'unfollow')]]);
        $profile = LINEUserProfile::firstOrFail();
        $this->assertNotNull($profile->unfollowed_at);

        $event = $this->event($source, 'follow');
        $event['follow']['isUnblocked'] = true;
        (new HandleWebhook)(['events' => [$event]]);
        $this->assertNull($profile->fresh()->unfollowed_at);
    }

    public function test_outgoing_logs_support_mass_assignment_and_missing_profiles(): void
    {
        $profile = LINEUserProfile::create(['line_user_id' => 'Uknown']);
        $api = new LINEMessagingAPI;
        $response = new LINEMessagingAPIResponseDto(200, 'request-id', [], '{}');
        $api->logPush($profile, new LINEMessageObject, $response);
        $api->logReply('event-id', $profile, new LINEMessageObject, $response);
        $api->logReply('anonymous-event', null, new LINEMessageObject, $response);

        $this->assertSame(3, LINEBotChatLog::count());
        $this->assertSame(2, $profile->chatLogs()->count());
        $this->assertNull(LINEBotChatLog::where('webhook_event_id', 'anonymous-event')->firstOrFail()->line_user_profile_id);
    }

    public function test_failed_or_invalid_profile_responses_preserve_stored_data(): void
    {
        $profile = LINEUserProfile::create(['line_user_id' => 'Uknown', 'profile' => ['display_name' => 'Existing']]);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push(['message' => 'Not found'], 404)
            ->push('Server error', 500)
            ->push('not json', 200)
            ->push([], 200)
            ->push(['userId' => 'Uother', 'displayName' => 'Wrong user'], 200);

        for ($i = 0; $i < 5; $i++) {
            $profile->updateProfile();
            $this->assertSame('Existing', $profile->fresh()->display_name);
        }
    }

    public function test_successful_profile_fetch_allows_missing_optional_fields(): void
    {
        $profile = LINEUserProfile::create(['line_user_id' => 'Uknown', 'profile' => ['picture_url' => 'old-picture']]);
        Http::fake(['*' => Http::response(['userId' => 'Uknown', 'displayName' => 'New name'])]);

        $profile->updateProfile();

        $this->assertSame('New name', $profile->fresh()->display_name);
        $this->assertNull($profile->profile['picture_url']);
        $this->assertNull($profile->profile['language']);
        $this->assertNull($profile->profile['status_message']);
    }

    public function test_connection_failure_preserves_profile_and_propagates(): void
    {
        $profile = LINEUserProfile::create(['line_user_id' => 'Uknown', 'profile' => ['display_name' => 'Existing']]);
        Http::fake(['*' => Http::failedConnection()]);

        try {
            $profile->updateProfile();
            $this->fail('Expected a connection exception.');
        } catch (ConnectionException) {
            $this->assertSame('Existing', $profile->fresh()->display_name);
        }
    }

    public function test_unfollowed_profile_is_not_fetched(): void
    {
        Http::fake();
        $profile = LINEUserProfile::create(['line_user_id' => 'Uknown', 'unfollowed_at' => now()]);
        $profile->updateProfile();
        Http::assertNothingSent();
    }

    public function test_reply_fallback_uses_conversation_id_and_skips_unknown_recipient(): void
    {
        foreach ([
            [['type' => 'group', 'groupId' => 'Cgroup', 'userId' => 'Uknown'], 'Cgroup'],
            [['type' => 'room', 'roomId' => 'Rroom'], 'Rroom'],
            [['type' => 'user', 'userId' => 'Uknown'], 'Uknown'],
            [['type' => 'user'], null],
        ] as [$source, $recipient]) {
            Http::fake([
                config('line.bot_reply_endpoint') => Http::response(['message' => 'Invalid reply token'], 400),
                config('line.bot_push_endpoint') => Http::response([], 200),
            ]);
            $response = (new LINEMessagingAPI)->replyOrPush(new LINEEventDto($this->event($source)), new LINEMessageObject);
            $this->assertSame($recipient === null ? 400 : 200, $response->status);
            Http::assertSentCount($recipient === null ? 1 : 2);
            if ($recipient !== null) {
                Http::assertSent(fn ($request) => $request->url() === config('line.bot_push_endpoint') && $request['to'] === $recipient);
            }
        }
    }

    public function test_upgrade_preserves_existing_logs_and_foreign_key(): void
    {
        $this->upgradeMigration()->down();
        // Reproduce the original published migration's 64-bit foreign key.
        Schema::table('line_bot_chat_logs', fn (Blueprint $table) => $table->dropForeign(['line_user_profile_id']));
        Schema::table('line_bot_chat_logs', fn (Blueprint $table) => $table->unsignedBigInteger('line_user_profile_id')->change());
        Schema::table('line_bot_chat_logs', fn (Blueprint $table) => $table->foreign('line_user_profile_id')->references('id')->on('line_user_profiles'));
        $profile = LINEUserProfile::create(['line_user_id' => 'Uknown']);
        $log = LINEBotChatLog::create(['type' => 4, 'line_user_profile_id' => $profile->id, 'payload' => []]);
        $this->upgradeMigration()->up();
        $this->assertTrue($log->fresh()->lineProfile->is($profile));
        $this->assertNull($log->fresh()->source_type);

        $this->expectException(QueryException::class);
        LINEBotChatLog::create(['type' => 4, 'line_user_profile_id' => 999, 'payload' => []]);
    }

    public function test_rollback_refuses_to_discard_logs_without_profiles(): void
    {
        LINEBotChatLog::create(['type' => 4, 'payload' => []]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot require a profile');
        $this->upgradeMigration()->down();
    }
}
