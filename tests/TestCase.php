<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Koramit\LaravelLINEBot\LINEBotServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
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
        (require __DIR__.'/../src/database/migrations/2026_11_18_000002_create_line_webhook_events_table.php')->up();
        (require __DIR__.'/../src/database/migrations/2026_12_02_000001_expand_line_user_profile_verify_code_column.php')->up();
        (require __DIR__.'/../src/database/migrations/2026_12_02_000002_add_line_account_verification_limits.php')->up();
        $this->clearCompletedPayloadsMigration()->up();
    }

    protected function initialMigration(): object
    {
        return require __DIR__.'/../src/database/migrations/2025_02_17_042120_create_line_user_profiles_table.php';
    }

    protected function clearCompletedPayloadsMigration(): object
    {
        return require __DIR__.'/../src/database/migrations/2026_12_03_000001_clear_completed_line_webhook_payloads.php';
    }

    protected function upgradeMigration(): object
    {
        return require __DIR__.'/../src/database/migrations/2026_11_18_000001_allow_webhooks_without_user_profiles.php';
    }

    protected function event(array $source = ['type' => 'user'], string $type = 'message'): array
    {
        return [
            'type' => $type,
            'source' => $source,
            'timestamp' => 1700000000000,
            'webhookEventId' => (string) Str::ulid(),
            'deliveryContext' => ['isRedelivery' => false],
            'mode' => 'active',
            'replyToken' => 'reply-token',
            'message' => ['id' => '123', 'type' => 'text', 'text' => 'Hello'],
        ];
    }
}
