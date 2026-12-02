<?php

namespace Koramit\LaravelLINEBot;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Koramit\LaravelLINEBot\DTOs\LINEEventDto;
use Koramit\LaravelLINEBot\DTOs\LINEMessagingAPIResponseDto;
use Koramit\LaravelLINEBot\Enums\LINEEventType;
use Koramit\LaravelLINEBot\Exceptions\LINEMessagingAPIRequestException;
use Koramit\LaravelLINEBot\Models\LINEBotChatLog;
use Koramit\LaravelLINEBot\Models\LINEUserProfile;

class LINEMessagingAPI
{
    /**
     * @throws LINEMessagingAPIRequestException
     */
    public function push(string $lineUserId, LINEMessageObject $messages, bool $notificationDisabled = false): LINEMessagingAPIResponseDto
    {
        return $this->makePost(config('line.bot_push_endpoint'), [
            'to' => $lineUserId,
            'messages' => $messages->get(),
            'notificationDisabled' => $notificationDisabled,
        ])->withSendingMethod(LINEEventType::PUSH);
    }

    /**
     * @throws LINEMessagingAPIRequestException
     */
    public function reply(string $replyToken, LINEMessageObject $messages, bool $notificationDisabled = false): LINEMessagingAPIResponseDto
    {
        return $this->makePost(config('line.bot_reply_endpoint'), [
            'replyToken' => $replyToken,
            'messages' => $messages->get(),
            'notificationDisabled' => $notificationDisabled,
        ])->withSendingMethod(LINEEventType::REPLY);
    }

    /**
     * @throws LINEMessagingAPIRequestException
     */
    public function replyOrPush(LINEEventDto $lineEventDto, LINEMessageObject $messages, bool $notificationDisabled = false): LINEMessagingAPIResponseDto
    {
        $response = $this->reply($lineEventDto->replyToken, $messages, $notificationDisabled);
        if (! ($response->status === 400) || ! ($response->data['message'] === 'Invalid reply token')) {
            return $response;
        }
        Log::notice('Invalid reply token webhook event id = {webhookEventId}', ['webhookEventId' => $lineEventDto->webhookEventId]);

        $recipientId = match ($lineEventDto->sourceType) {
            'group' => $lineEventDto->groupId,
            'room' => $lineEventDto->roomId,
            default => $lineEventDto->userId,
        };

        if ($recipientId === null) {
            return $response;
        }

        return $this->push($recipientId, $messages, $notificationDisabled);
    }

    /**
     * @throws LINEMessagingAPIRequestException
     */
    public function loadingAnimationStart(string $lineUserId, int $loadingSeconds = 5): void
    {
        $this->makePost(config('line.bot_loading_animation_endpoint'), [
            'chatId' => $lineUserId,
            'loadingSeconds' => $loadingSeconds,
        ]);
    }

    public function validateMessageObject(LINEMessageObject $message): array
    {
        try {
            $response = $this->makePost(config('line.validate_message_object_endpoint'), [
                'messages' => $message->get(),
            ]);
        } catch (LINEMessagingAPIRequestException $e) {
            return $e->body;
        }

        return $response->data;
    }

    /**
     * @throws LINEMessagingAPIRequestException
     */
    protected function makePost(string $endpoint, array $body): LINEMessagingAPIResponseDto
    {
        try {
            $request = Http::withToken(config('line.bot_channel_access_token'))
                ->acceptJson()
                ->connectTimeout(config('line.api_connect_timeout_seconds'))
                ->timeout(config('line.api_timeout_seconds'));

            // Push is the only retry-key-supported API currently exposed here.
            if ($endpoint === config('line.bot_push_endpoint')) {
                $request->withHeader('X-Line-Retry-Key', Str::uuid()->toString())->retry(
                    config('line.api_retry_times'),
                    config('line.api_retry_delay_milliseconds'),
                    fn (?Exception $exception) => $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError()),
                    false,
                );
            }

            $response = $request->post($endpoint, $body);
        } catch (Exception $e) {
            throw new LINEMessagingAPIRequestException($e->getMessage(), $e->getCode(), []);
        }

        $data = $response->json();

        return new LINEMessagingAPIResponseDto(
            $response->status(),
            $response->header('X-Line-Request-Id'),
            is_array($data) ? $data : [],
            $response->body(),
            $response->header('X-Line-Accepted-Request-Id') ?: null,
        );
    }

    public function logPush(?LINEUserProfile $profile, LINEMessageObject $messageObject, LINEMessagingAPIResponseDto $response): void
    {
        $this->writePushLog($profile, $messageObject, $response, null);
    }

    private function writePushLog(?LINEUserProfile $profile, LINEMessageObject $messageObject, LINEMessagingAPIResponseDto $response, ?string $webhookEventId): void
    {
        LINEBotChatLog::query()
            ->create([
                'line_user_profile_id' => $profile?->id,
                'user_id' => $profile?->user_id,
                'type' => LINEEventType::PUSH,
                'webhook_event_id' => $webhookEventId,
                'request_id' => $response->lineAcceptedRequestId ?? $response->lineRequestId,
                'request_status' => $response->status,
                'processed_at' => now(),
                'payload' => $this->mergeRequestResponseToSentMessages($messageObject, $response),
            ]);
    }

    public function logReply(string $webhookEventId, ?LINEUserProfile $profile, LINEMessageObject $messageObject, LINEMessagingAPIResponseDto $response): void
    {
        LINEBotChatLog::query()
            ->create([
                'line_user_profile_id' => $profile?->id,
                'user_id' => $profile?->user_id,
                'type' => LINEEventType::REPLY,
                'webhook_event_id' => $webhookEventId,
                'request_id' => $response->lineRequestId,
                'request_status' => $response->status,
                'processed_at' => now(),
                'payload' => $this->mergeRequestResponseToSentMessages($messageObject, $response),
            ]);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function logReplyOrPush(string $webhookEventId, ?LINEUserProfile $profile, LINEMessageObject $messageObject, LINEMessagingAPIResponseDto $response): void
    {
        match ($response->sendingMethod) {
            LINEEventType::REPLY => $this->logReply($webhookEventId, $profile, $messageObject, $response),
            LINEEventType::PUSH => $this->writePushLog($profile, $messageObject, $response, $webhookEventId),
            default => throw new InvalidArgumentException('Response has no reply or push sending method. Use logReply() or logPush() explicitly.'),
        };
    }

    protected function mergeRequestResponseToSentMessages(LINEMessageObject $messageObject, LINEMessagingAPIResponseDto $response): array
    {
        $payload = $messageObject->get();
        $sentMessages = $response->data['sentMessages'] ?? null;
        if (! $sentMessages) {
            if (! $response->isAccepted()) {
                $payload[] = ['errors' => $response->data];
            }

            return $payload;
        }

        foreach ($sentMessages as $index => $sentMessage) {
            $payload[$index]['sentMessage'] = $sentMessage;
        }

        return $payload;
    }
}
