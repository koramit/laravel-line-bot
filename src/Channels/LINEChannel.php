<?php

namespace Koramit\LaravelLINEBot\Channels;

use Illuminate\Notifications\Notification;
use Koramit\LaravelLINEBot\DTOs\LINEMessagingAPIResponseDto;
use Koramit\LaravelLINEBot\Exceptions\LINENotificationFailedException;
use Koramit\LaravelLINEBot\LINEMessageObject;
use Koramit\LaravelLINEBot\LINEMessagingAPI;
use UnexpectedValueException;

class LINEChannel
{
    public function __construct(private readonly LINEMessagingAPI $api) {}

    public function send(object $notifiable, Notification $notification): ?LINEMessagingAPIResponseDto
    {
        $recipient = $notifiable->routeNotificationFor('line', $notification);
        if ($recipient === null) {
            return null;
        }

        if (! is_string($recipient) || trim($recipient) === '') {
            throw new UnexpectedValueException('The LINE notification route must be a non-empty recipient ID or null.');
        }

        if (! is_callable([$notification, 'toLine'])) {
            throw new UnexpectedValueException('A LINE notification must define a public toLine() method.');
        }

        $message = $notification->toLine($notifiable);
        if (! $message instanceof LINEMessageObject) {
            throw new UnexpectedValueException('The toLine() method must return a LINEMessageObject.');
        }

        $response = $this->api->push($recipient, $message);
        if (! $response->isAccepted()) {
            throw new LINENotificationFailedException($response);
        }

        return $response;
    }
}
