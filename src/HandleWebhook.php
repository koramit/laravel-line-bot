<?php

namespace Koramit\LaravelLINEBot;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Koramit\LaravelLINEBot\DTOs\LINEEventDto;
use Koramit\LaravelLINEBot\Enums\LINEEventType;
use Koramit\LaravelLINEBot\Enums\LINEWebhookEventStatus;
use Koramit\LaravelLINEBot\Events\AccountLinked;
use Koramit\LaravelLINEBot\Events\BeaconConnected;
use Koramit\LaravelLINEBot\Events\BotJoined;
use Koramit\LaravelLINEBot\Events\BotWasKicked;
use Koramit\LaravelLINEBot\Events\MemberJoined;
use Koramit\LaravelLINEBot\Events\MemberLeft;
use Koramit\LaravelLINEBot\Events\MembershipUpdated;
use Koramit\LaravelLINEBot\Events\MessageReceived;
use Koramit\LaravelLINEBot\Events\MessageUnsent;
use Koramit\LaravelLINEBot\Events\PostbackReceived;
use Koramit\LaravelLINEBot\Events\UserFollowed;
use Koramit\LaravelLINEBot\Events\UserUnfollowed;
use Koramit\LaravelLINEBot\Events\VideoViewCompleted;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;
use Koramit\LaravelLINEBot\Models\LINEWebhookEvent;
use LogicException;
use Throwable;

class HandleWebhook
{
    public function __invoke(array $payload): void
    {
        foreach ($this->store($payload) as $id) {
            $this->process($id);
        }
    }

    /**
     * Persist the complete batch before the controller acknowledges receipt.
     *
     * @return list<int>
     */
    public function store(array $payload): array
    {
        $events = $payload['events'] ?? [];
        if (! is_array($events)) {
            throw new InvalidArgumentException('Webhook events must be an array.');
        }

        return DB::transaction(function () use ($events) {
            $ids = [];
            foreach ($events as $event) {
                $eventId = is_array($event) ? ($event['webhookEventId'] ?? null) : null;
                if (! is_string($eventId) || $eventId === '' || strlen($eventId) > 26) {
                    throw new InvalidArgumentException('Each webhook event must have a webhookEventId of up to 26 characters.');
                }

                $stored = LINEWebhookEvent::query()->firstOrCreate(
                    ['webhook_event_id' => $eventId],
                    ['payload' => $event],
                );
                $ids[] = $stored->id;
            }

            return array_values(array_unique($ids));
        });
    }

    /**
     * Claim and process one stored event. A false result means it was not claimed
     * or its claim expired and was taken over by another attempt.
     */
    public function process(int $id): bool
    {
        // These events dispatch after commit. An outer transaction would prevent
        // us from observing synchronous listener failures before marking completion.
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Stored webhooks must be processed outside a database transaction.');
        }

        $token = (string) Str::uuid();
        $claimed = LINEWebhookEvent::query()->whereKey($id)->retryable()->update([
            'status' => LINEWebhookEventStatus::PROCESSING,
            'processing_token' => $token,
            'claimed_at' => now(),
            'attempts' => DB::raw('attempts + 1'),
        ]);
        if ($claimed === 0) {
            return false;
        }

        try {
            $prepared = $this->prepare($id, $token);
            if ($prepared === null) {
                return false;
            }
            [$dto, $profile, $log] = $prepared;
            $this->dispatch($dto, $profile, $log);

            return DB::transaction(function () use ($id, $token, $log) {
                // The chat log keeps the event. A completed record keeps only its ID and status,
                // which is enough to skip a redelivery, so the payload is not stored twice.
                $completed = LINEWebhookEvent::query()->whereKey($id)->where('processing_token', $token)->update([
                    'status' => LINEWebhookEventStatus::COMPLETED,
                    'completed_at' => now(),
                    'payload' => null,
                    'processing_token' => null,
                    'claimed_at' => null,
                    'last_error' => null,
                ]);
                if ($completed === 0) {
                    return false;
                }

                $log->processed_at = now();
                $log->save();

                return true;
            });
        } catch (Throwable $exception) {
            LINEWebhookEvent::query()->whereKey($id)->where('processing_token', $token)->update([
                'status' => LINEWebhookEventStatus::FAILED,
                'processing_token' => null,
                'claimed_at' => null,
                'last_error' => Str::limit($exception::class.': '.$exception->getMessage(), 16000),
            ]);

            throw $exception;
        }
    }

    private function prepare(int $id, string $token): ?array
    {
        return DB::transaction(function () use ($id, $token) {
            $stored = LINEWebhookEvent::query()->whereKey($id)
                ->where('processing_token', $token)->lockForUpdate()->first();
            if ($stored === null) {
                return null;
            }
            $dto = new LINEEventDto($stored->payload);

            // A failed listener may have already acted on this log. Reuse it so
            // listeners can use the stable event/log ID to make retries safe.
            if ($stored->chat_log_id !== null) {
                $log = $stored->chatLog()->firstOrFail();

                return [$dto, $log->lineProfile?->ensurePendingVerifyCode(), $log];
            }

            $profile = $dto->userId !== null
                ? LINEUserProfile::query()->firstOrCreate(['line_user_id' => $dto->userId])->ensurePendingVerifyCode()
                : null;

            $log = LINEBotChatLog::query()->create([
                'type' => $dto->eventType,
                'webhook_event_id' => $dto->webhookEventId,
                'line_user_profile_id' => $profile?->id,
                'user_id' => $profile?->user_id,
                'source_type' => $dto->sourceType,
                'group_id' => $dto->groupId,
                'room_id' => $dto->roomId,
                'payload' => $stored->payload,
            ]);
            $stored->chat_log_id = $log->id;
            $stored->save();

            return [$dto, $profile, $log];
        }, 3);
    }

    private function dispatch(LINEEventDto $dto, ?LINEUserProfile $profile, LINEBotChatLog $log): void
    {
        match ($dto->eventType) {
            LINEEventType::FOLLOW => UserFollowed::dispatch($dto, $profile, $log),
            LINEEventType::UNFOLLOW => UserUnfollowed::dispatch($dto, $profile, $log),
            LINEEventType::MESSAGE => MessageReceived::dispatch($dto, $profile, $log),
            LINEEventType::UNSEND => MessageUnsent::dispatch($dto, $profile, $log),
            LINEEventType::JOIN => BotJoined::dispatch($dto, $profile, $log),
            LINEEventType::LEAVE => BotWasKicked::dispatch($dto, $profile, $log),
            LINEEventType::MEMBER_JOIN => MemberJoined::dispatch($dto, $profile, $log),
            LINEEventType::MEMBER_LEAVE => MemberLeft::dispatch($dto, $profile, $log),
            LINEEventType::POSTBACK => PostbackReceived::dispatch($dto, $profile, $log),
            LINEEventType::VIDEO_VIEWING_COMPLETE => VideoViewCompleted::dispatch($dto, $profile, $log),
            LINEEventType::BEACON => BeaconConnected::dispatch($dto, $profile, $log),
            LINEEventType::ACCOUNT_LINK => AccountLinked::dispatch($dto, $profile, $log),
            LINEEventType::MEMBERSHIP => MembershipUpdated::dispatch($dto, $profile, $log),
            default => null
        };
    }
}
