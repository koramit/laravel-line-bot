<?php

namespace Koramit\LaravelLINEBot;

use Koramit\LaravelLINEBot\Exceptions\InvalidLINEBotVerifyCode;
use Koramit\LaravelLINEBot\Exceptions\LINEVerificationAttemptLimitExceeded;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;
use LogicException;
use RuntimeException;

class VerifyUser
{
    private const MAX_FAILURES = 5;

    private const WINDOW_SECONDS = 15 * 60;

    /**
     * @throws InvalidLINEBotVerifyCode
     */
    public function __invoke(string $verifyCode, int $userId): LINEUserProfile
    {
        $connection = (new LINEUserProfile)->getConnection();
        if ($connection->transactionLevel() > 0) {
            throw new LogicException('LINE verification must run outside an existing database transaction.');
        }

        $result = $connection->transaction(function () use ($connection, $verifyCode, $userId) {
            // The account row exists even when it has no linked LINE profile or failures.
            $user = $connection->table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
            if ($user === null) {
                return new InvalidLINEBotVerifyCode('invalid verify code');
            }

            $attempts = $connection->table('line_verification_failures')->where('user_id', $userId);
            $failures = (clone $attempts)->orderBy('failed_at')->get(['id', 'failed_at']);
            $now = now()->getTimestamp();
            $cutoff = $now - self::WINDOW_SECONDS;
            $recentFailures = $failures->where('failed_at', '>', $cutoff);
            if ($recentFailures->count() >= self::MAX_FAILURES) {
                return new LINEVerificationAttemptLimitExceeded((int) $recentFailures->first()->failed_at - $cutoff);
            }

            $profile = preg_match('/\A[0-9]{4,12}\z/', $verifyCode) === 1
                ? LINEUserProfile::query()->fromPendingVerifyCode($verifyCode)->lockForUpdate()->first()
                : null;
            if ($profile === null || ! $profile->hasPendingVerifyCode()) {
                $attempts->whereIn('id', $failures->where('failed_at', '<=', $cutoff)->pluck('id'))->delete();
                $connection->table('line_verification_failures')->insert([
                    'user_id' => $userId,
                    'failed_at' => now()->getTimestamp(),
                ]);

                return new InvalidLINEBotVerifyCode('invalid verify code');
            }

            foreach (LINEUserProfile::query()
                ->where('user_id', $userId)
                ->where('id', '!=', $profile->id)
                ->lockForUpdate()->get() as $anotherProfile) {
                $anotherProfile->verified_at = null;
                $anotherProfile->verify_code = null;
                $anotherProfile->verify_code_expires_at = null;
                $anotherProfile->user_id = null;
                if (! $anotherProfile->save()) {
                    throw new RuntimeException('Unable to unlink the previous LINE profile.');
                }
            }

            $profile->verified_at = now();
            $profile->user_id = $userId;
            $profile->verify_code = null;
            $profile->verify_code_expires_at = null;
            if (! $profile->save()) {
                throw new RuntimeException('Unable to link the LINE profile.');
            }

            return $profile;
        }, 3);

        // Throw after the transaction commits so an invalid submission is counted.
        if ($result instanceof InvalidLINEBotVerifyCode) {
            throw $result;
        }

        return $result;
    }
}
