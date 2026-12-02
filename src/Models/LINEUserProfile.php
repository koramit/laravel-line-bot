<?php

namespace Koramit\LaravelLINEBot\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * @property int $id
 * @property string|null $verify_code
 * @property Carbon|null $verify_code_expires_at
 * @property Carbon|null $verified_at
 * @property string $line_user_id
 * @property AsEncryptedArrayObject|null $profile
 * @property int|null $user_id
 * @property Carbon|null $unfollowed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read bool $connected
 * @property-read string|null $display_name
 *
 * @method static Builder<static>|LINEUserProfile fromPendingVerifyCode(string $verifyCode)
 * @method static Builder<static>|LINEUserProfile newModelQuery()
 * @method static Builder<static>|LINEUserProfile newQuery()
 * @method static Builder<static>|LINEUserProfile query()
 * @method static Builder<static>|LINEUserProfile whereCreatedAt($value)
 * @method static Builder<static>|LINEUserProfile whereId($value)
 * @method static Builder<static>|LINEUserProfile whereLineUserId($value)
 * @method static Builder<static>|LINEUserProfile whereProfile($value)
 * @method static Builder<static>|LINEUserProfile whereUnfollowedAt($value)
 * @method static Builder<static>|LINEUserProfile whereUpdatedAt($value)
 * @method static Builder<static>|LINEUserProfile whereUserId($value)
 * @method static Builder<static>|LINEUserProfile whereVerifiedAt($value)
 * @method static Builder<static>|LINEUserProfile whereVerifyCode($value)
 *
 * @property-read Collection<int, LINEBotChatLog> $chatLogs
 * @property-read int|null $chat_logs_count
 *
 * @mixin \Eloquent
 */
class LINEUserProfile extends Model
{
    private const VERIFY_CODE_GENERATION_ATTEMPTS = 32;

    protected $table = 'line_user_profiles';

    protected $fillable = [
        'line_user_id',
        'profile',
        'verify_code',
        'verify_code_expires_at',
        'verified_at',
        'user_id',
        'unfollowed_at',
    ];

    protected function casts(): array
    {
        return [
            'profile' => AsEncryptedArrayObject::class,
            'verify_code_expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'unfollowed_at' => 'datetime',
        ];
    }

    public function chatLogs(): HasMany
    {
        return $this->hasMany(LINEBotChatLog::class, 'line_user_profile_id', 'id');
    }

    protected function connected(): Attribute
    {
        return Attribute::make(get: fn () => $this->verified_at && $this->user_id);
    }

    protected function displayName(): Attribute
    {
        return Attribute::make(get: fn () => $this->profile['display_name'] ?? null);
    }

    public function scopeFromPendingVerifyCode(Builder $query, string $verifyCode): void
    {
        $query->whereNull('verified_at')
            ->where('verify_code', $verifyCode)
            ->where('verify_code_expires_at', '>', now());
    }

    public function hasPendingVerifyCode(): bool
    {
        return $this->verified_at === null
            && $this->verify_code !== null
            && $this->verify_code_expires_at?->isFuture() === true;
    }

    public function genVerifyCode(): void
    {
        $codeLength = $this->verifyCodeLength();
        for ($attempt = 0; $attempt < self::VERIFY_CODE_GENERATION_ATTEMPTS; $attempt++) {
            $code = $this->randomVerifyCode($codeLength);
            if (! $this->newQuery()->where('verify_code', $code)->exists()) {
                $this->setPendingVerifyCode($code);

                return;
            }
        }

        throw new RuntimeException('Unable to allocate a LINE verification code.');
    }

    /** Return the current database profile, issuing a code if it needs one. */
    public function ensurePendingVerifyCode(): self
    {
        $connection = $this->getConnection();

        return $connection->transaction(function () use ($connection) {
            $profile = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            if ($profile->verified_at !== null || $profile->hasPendingVerifyCode()) {
                return $profile;
            }

            $codeLength = $this->verifyCodeLength();
            $previousCode = $profile->verify_code;
            for ($attempt = 0; $attempt < self::VERIFY_CODE_GENERATION_ATTEMPTS; $attempt++) {
                $code = $this->randomVerifyCode($codeLength);
                if ($code === $previousCode) {
                    continue;
                }

                $reservation = $this->newQuery()->where('verify_code', $code)->first();
                if ($reservation && ($reservation->verified_at !== null || $reservation->hasPendingVerifyCode())) {
                    continue;
                }

                try {
                    // Use a savepoint so a unique-index collision can be retried on PostgreSQL.
                    return $connection->transaction(function () use ($reservation, $code, $profile) {
                        if ($reservation !== null) {
                            $this->newQuery()->whereKey($reservation->getKey())
                                ->where('verify_code', $code)
                                ->whereNull('verified_at')
                                ->where(fn (Builder $query) => $query->whereNull('verify_code_expires_at')
                                    ->orWhere('verify_code_expires_at', '<=', now()))
                                ->update(['verify_code' => null, 'verify_code_expires_at' => null]);
                        }

                        $profile->setPendingVerifyCode($code);
                        if (! $profile->save()) {
                            throw new RuntimeException('Unable to save the LINE verification code.');
                        }

                        return $profile;
                    });
                } catch (UniqueConstraintViolationException) {
                    // Another profile reserved the code before this save.
                }
            }

            throw new RuntimeException('Unable to allocate a LINE verification code.');
        }, 3);
    }

    private function verifyCodeLength(): int
    {
        $codeLength = (int) config('line.bot_verify_code_length', 4);
        if ($codeLength < 4 || $codeLength > 12) {
            throw new InvalidArgumentException('line.bot_verify_code_length must be between 4 and 12 digits.');
        }

        return $codeLength;
    }

    private function randomVerifyCode(int $codeLength): string
    {
        return str_pad((string) random_int(0, 10 ** $codeLength - 1), $codeLength, '0', STR_PAD_LEFT);
    }

    private function setPendingVerifyCode(string $code): void
    {
        $this->verify_code = $code;
        $this->verify_code_expires_at = now()->addMinutes(10)->startOfSecond();
    }

    public function updateProfile(): void
    {
        if ($this->unfollowed_at) {
            return;
        }

        $response = Http::withToken(config('line.bot_channel_access_token'))
            ->get(config('line.bot_get_user_profile_endpoint').$this->line_user_id);

        $profile = $response->json();

        if (! $response->successful()
            || ! is_array($profile)
            || ($profile['userId'] ?? null) !== $this->line_user_id
            || ! is_string($profile['displayName'] ?? null)) {
            return;
        }

        $this->profile = [
            'display_name' => $profile['displayName'] ?? null,
            'language' => $profile['language'] ?? null,
            'picture_url' => $profile['pictureUrl'] ?? null,
            'status_message' => $profile['statusMessage'] ?? null,
        ];

        $this->save();
    }

    public function unfollow(): void
    {
        $this->touch('unfollowed_at');
    }
}
