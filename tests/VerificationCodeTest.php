<?php

namespace Koramit\LaravelLINEBot\Tests;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Koramit\LaravelLINEBot\Enums\LINEEventType;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;
use PHPUnit\Framework\Attributes\DataProvider;

class VerificationCodeTest extends TestCase
{
    protected function expansionMigration(): object
    {
        return require __DIR__.'/../src/database/migrations/2026_12_02_000001_expand_line_user_profile_verify_code_column.php';
    }

    #[DataProvider('codeLengths')]
    public function test_generated_codes_use_the_configured_digit_count_and_can_be_saved(int|string $length): void
    {
        config(['line.bot_verify_code_length' => $length, 'line.verify_code_length' => 2]);
        $profile = LINEUserProfile::create(['line_user_id' => 'Urecipient']);

        $profile->genVerifyCode();
        $profile->save();

        $code = $profile->fresh()->verify_code;
        $this->assertMatchesRegularExpression('/^\d{'.$length.'}$/D', $code);
        $this->assertTrue(LINEUserProfile::fromPendingVerifyCode($code)->firstOrFail()->is($profile));
    }

    public static function codeLengths(): array
    {
        return [
            'minimum and default length' => [4],
            'six digits' => [6],
            'environment string' => ['8'],
            'maximum' => [12],
        ];
    }

    #[DataProvider('invalidCodeLengths')]
    public function test_unsupported_lengths_are_rejected_without_replacing_existing_code(int|string $length): void
    {
        config(['line.bot_verify_code_length' => $length]);
        $profile = new LINEUserProfile(['verify_code' => '0012']);

        try {
            $profile->genVerifyCode();
            $this->fail('Expected an unsupported verification-code length to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('line.bot_verify_code_length must be between 4 and 12 digits.', $exception->getMessage());
            $this->assertSame('0012', $profile->verify_code);
        }
    }

    public static function invalidCodeLengths(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'one digit' => [1],
            'two digits' => [2],
            'three digits' => [3],
            'below minimum environment string' => ['3'],
            'too long' => [13],
            'above maximum environment string' => ['13'],
        ];
    }

    public function test_missing_length_configuration_uses_the_four_digit_default(): void
    {
        $line = config('line');
        unset($line['bot_verify_code_length']);
        config(['line' => $line]);
        $profile = new LINEUserProfile;

        $profile->genVerifyCode();

        $this->assertMatchesRegularExpression('/^\d{4}$/D', $profile->verify_code);
    }

    public function test_length_change_preserves_existing_pending_codes(): void
    {
        $oldProfile = LINEUserProfile::create([
            'line_user_id' => 'Uold', 'verify_code' => '0012', 'verify_code_expires_at' => now()->addMinutes(10),
        ]);
        config(['line.bot_verify_code_length' => 6]);
        $newProfile = LINEUserProfile::create(['line_user_id' => 'Unew']);
        $newProfile->genVerifyCode();
        $newProfile->save();

        $this->assertSame('0012', $oldProfile->fresh()->verify_code);
        $this->assertMatchesRegularExpression('/^\d{6}$/D', $newProfile->fresh()->verify_code);
        $this->assertTrue(LINEUserProfile::fromPendingVerifyCode('0012')->firstOrFail()->is($oldProfile));
    }

    public function test_upgrade_preserves_existing_codes_nullability_and_relationships(): void
    {
        Schema::table('line_user_profiles', function (Blueprint $table) {
            $table->string('verify_code', 4)->nullable()->change();
        });
        DB::table('users')->insert(['id' => 1]);
        $profile = LINEUserProfile::create([
            'line_user_id' => 'Uold', 'verify_code' => '0012', 'user_id' => 1, 'verified_at' => now(),
        ]);
        $withoutCode = LINEUserProfile::create(['line_user_id' => 'UwithoutCode']);
        $log = LINEBotChatLog::create([
            'type' => LINEEventType::MESSAGE, 'line_user_profile_id' => $profile->id, 'payload' => [],
        ]);
        config(['line.bot_verify_code_length' => 6]);

        $this->expansionMigration()->up();

        $this->assertSame('0012', $profile->fresh()->verify_code);
        $this->assertSame(1, $profile->fresh()->user_id);
        $this->assertNotNull($profile->fresh()->verified_at);
        $this->assertNull($withoutCode->fresh()->verify_code);
        $this->assertTrue($log->fresh()->lineProfile->is($profile));
    }

    public function test_rollback_does_not_shrink_or_truncate_longer_codes(): void
    {
        $profile = LINEUserProfile::create(['line_user_id' => 'Urecipient', 'verify_code' => '001234']);

        $queries = DB::connection()->pretend(fn () => $this->expansionMigration()->down());

        $this->assertSame([], $queries);
        $this->assertSame('001234', $profile->fresh()->verify_code);
    }

    public function test_migration_refuses_to_truncate_an_existing_code_longer_than_twelve_characters(): void
    {
        // Reproduce an installation that previously allowed longer codes.
        Schema::table('line_user_profiles', function (Blueprint $table) {
            $table->string('verify_code', 255)->nullable()->change();
        });
        $profile = LINEUserProfile::create(['line_user_id' => 'Urecipient', 'verify_code' => '0012345678901']);

        try {
            $this->expansionMigration()->up();
            $this->fail('Expected the migration to refuse truncation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('while longer codes exist', $exception->getMessage());
            $this->assertSame('0012345678901', $profile->fresh()->verify_code);
        }
    }

    public function test_fresh_and_upgrade_mysql_sql_use_capacity_independent_of_configuration(): void
    {
        config(['line.bot_verify_code_length' => 6, 'line.verify_code_length' => 2]);
        $freshSql = $this->mysqlSql(fn () => $this->initialMigration()->up());
        $upgradeSql = $this->mysqlSql(fn () => $this->expansionMigration()->up());

        // SQLite ignores varchar limits, so also check the SQL for an enforcing engine.
        $this->assertStringContainsString('`verify_code` varchar(12) null', $freshSql);
        $this->assertStringContainsString('modify `verify_code` varchar(12) null', $upgradeSql);
    }

    private function mysqlSql(Closure $migration): string
    {
        // Pretend mode compiles SQL without connecting to a MySQL server.
        $connection = new MySqlConnection(DB::connection()->getPdo(), 'testing', '', ['driver' => 'mysql', 'version' => '8.0.0']);
        $originalSchema = Schema::getFacadeRoot();
        Schema::swap($connection->getSchemaBuilder());
        try {
            return implode("\n", array_column($connection->pretend($migration), 'query'));
        } finally {
            Schema::swap($originalSchema);
        }
    }
}
