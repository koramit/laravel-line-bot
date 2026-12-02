<?php

namespace Koramit\LaravelLINEBot\Tests;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Koramit\LaravelLINEBot\Exceptions\InvalidLINEBotVerifyCode;
use Koramit\LaravelLINEBot\Exceptions\LINEVerificationAttemptLimitExceeded;
use Koramit\LaravelLINEBot\HandleWebhook;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;
use Koramit\LaravelLINEBot\VerifyUser;
use LogicException;
use RuntimeException;

class AccountVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        $this->freezeSecond();
    }

    public function test_webhooks_keep_an_active_code_and_issue_a_fresh_one_at_expiry(): void
    {
        $source = ['type' => 'user', 'userId' => 'Urecipient'];
        $handle = new HandleWebhook;
        $handle(['events' => [$this->event($source)]]);
        $profile = LINEUserProfile::firstOrFail();
        $originalCode = $profile->verify_code;
        $this->assertSame(now()->addMinutes(10)->getTimestamp(), $profile->verify_code_expires_at->getTimestamp());

        $this->travel(599)->seconds();
        $handle(['events' => [$this->event($source)]]);
        $this->assertSame($originalCode, $profile->fresh()->verify_code);
        $this->assertTrue($profile->fresh()->hasPendingVerifyCode());

        $this->travel(1)->second();
        $this->assertFalse($profile->fresh()->hasPendingVerifyCode());
        $this->assertInvalidCode($originalCode, 1);
        $handle(['events' => [$this->event($source)]]);
        $profile->refresh();
        $this->assertNotSame($originalCode, $profile->verify_code);
        $this->assertSame(now()->addMinutes(10)->getTimestamp(), $profile->verify_code_expires_at->getTimestamp());
    }

    public function test_success_consumes_the_code_and_replaces_the_previous_link(): void
    {
        $previous = LINEUserProfile::create(['line_user_id' => 'Uprevious', 'user_id' => 1, 'verified_at' => now()]);
        $pending = LINEUserProfile::create(['line_user_id' => 'Upending'])->ensurePendingVerifyCode();
        $originalCode = $pending->verify_code;
        $this->travel(599)->seconds();

        $linked = (new VerifyUser)($originalCode, 1);
        $this->assertTrue($linked->is($pending));
        $this->assertTrue($linked->connected);
        $this->assertSame(1, $linked->user_id);
        $this->assertNull($linked->verify_code);
        $this->assertNull($linked->verify_code_expires_at);
        $this->assertNull($previous->fresh()->user_id);
        $this->assertNull($previous->fresh()->verified_at);
        $this->assertInvalidCode($originalCode, 2);

        (new HandleWebhook)(['events' => [$this->event(['type' => 'user', 'userId' => 'Upending'])]]);
        $this->assertNull($linked->fresh()->verify_code);
        $this->assertTrue($linked->fresh()->connected);
    }

    public function test_link_failure_rolls_back_the_unlink_and_keeps_the_code_redeemable(): void
    {
        $previous = LINEUserProfile::create(['line_user_id' => 'Uprevious', 'user_id' => 1, 'verified_at' => now()]);
        $pending = LINEUserProfile::create(['line_user_id' => 'Upending'])->ensurePendingVerifyCode();
        LINEUserProfile::updating(fn (LINEUserProfile $profile) => $profile->is($pending) ? false : null);

        try {
            (new VerifyUser)($pending->verify_code, 1);
            $this->fail('Expected linking to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to link the LINE profile.', $exception->getMessage());
        }

        $this->assertTrue($previous->fresh()->connected);
        $this->assertNull($pending->fresh()->user_id);
        $this->assertTrue($pending->fresh()->hasPendingVerifyCode());
        $this->assertDatabaseEmpty('line_verification_failures');
    }

    public function test_failures_use_a_rolling_window_per_account_and_block_a_valid_code(): void
    {
        $this->assertInvalidCode('bad code', 1);
        $this->travel(5)->minutes();
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->assertInvalidCode('bad code', 1);
        }
        $this->travel(5)->minutes();
        $pending = LINEUserProfile::create(['line_user_id' => 'Upending'])->ensurePendingVerifyCode();

        try {
            (new VerifyUser)($pending->verify_code, 1);
            $this->fail('Expected the account to be rate limited.');
        } catch (LINEVerificationAttemptLimitExceeded $exception) {
            $this->assertSame(300, $exception->retryAfterSeconds);
        }

        $otherPending = LINEUserProfile::create(['line_user_id' => 'Uother'])->ensurePendingVerifyCode();
        $this->assertSame(2, (new VerifyUser)($otherPending->verify_code, 2)->user_id);
        $this->assertDatabaseCount('line_verification_failures', 5);

        $this->travel(5)->minutes();
        $this->assertSame(1, (new VerifyUser)($pending->verify_code, 1)->user_id);
        $this->assertInvalidCode('bad code', 1);
        $this->assertDatabaseCount('line_verification_failures', 5);
        $this->expectException(LINEVerificationAttemptLimitExceeded::class);
        (new VerifyUser)('bad code', 1);
    }

    public function test_the_database_rejects_duplicate_code_reservations(): void
    {
        $profile = LINEUserProfile::create(['line_user_id' => 'Ufirst'])->ensurePendingVerifyCode();

        $this->expectException(UniqueConstraintViolationException::class);
        LINEUserProfile::create(['line_user_id' => 'Usecond', 'verify_code' => $profile->verify_code]);
    }

    public function test_a_full_code_space_fails_in_bounded_time_and_expired_codes_can_be_reused(): void
    {
        foreach (array_chunk(range(0, 9999), 250) as $chunk) {
            DB::table('line_user_profiles')->insert(array_map(fn (int $number) => [
                'line_user_id' => 'U'.$number,
                'verify_code' => sprintf('%04d', $number),
                'verify_code_expires_at' => now()->addMinutes(10),
            ], $chunk));
        }
        $new = LINEUserProfile::create(['line_user_id' => 'Unew']);

        try {
            $new->ensurePendingVerifyCode();
            $this->fail('Expected allocation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to allocate a LINE verification code.', $exception->getMessage());
            $this->assertNull($new->fresh()->verify_code);
        }

        $this->travel(10)->minutes();
        $new = $new->ensurePendingVerifyCode();
        $this->assertTrue($new->hasPendingVerifyCode());
        $this->assertSame(1, LINEUserProfile::where('verify_code', $new->verify_code)->count());
        $this->assertNull(LINEUserProfile::where('line_user_id', 'U'.(int) $new->verify_code)->firstOrFail()->verify_code);
    }

    public function test_upgrading_discards_undated_codes_and_preserves_account_links(): void
    {
        $migration = require __DIR__.'/../src/database/migrations/2026_12_02_000002_add_line_account_verification_limits.php';
        $migration->down();
        $pending = LINEUserProfile::create(['line_user_id' => 'Uold', 'verify_code' => '0123']);
        $linked = LINEUserProfile::create(['line_user_id' => 'Ulinked', 'verify_code' => '0123', 'user_id' => 1, 'verified_at' => now()]);

        $migration->up();

        $this->assertNull($pending->fresh()->verify_code);
        $this->assertNull($linked->fresh()->verify_code);
        $this->assertTrue($linked->fresh()->connected);
        $this->assertInvalidCode('0123', 2);
        $this->assertTrue($pending->ensurePendingVerifyCode()->hasPendingVerifyCode());
    }

    public function test_verification_requires_its_own_transaction_to_record_failures(): void
    {
        $this->expectException(LogicException::class);
        DB::transaction(fn () => (new VerifyUser)('0123', 1));
    }

    private function assertInvalidCode(string $code, int $userId): void
    {
        try {
            (new VerifyUser)($code, $userId);
            $this->fail('Expected the code to be invalid.');
        } catch (InvalidLINEBotVerifyCode $exception) {
            $this->assertSame(InvalidLINEBotVerifyCode::class, $exception::class);
        }
    }
}
