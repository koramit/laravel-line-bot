<?php

namespace Koramit\LaravelLINEBot\Exceptions;

use Koramit\LaravelLINEBot\DTOs\LINEMessagingAPIResponseDto;

class LINENotificationFailedException extends LINEMessagingAPIRequestException
{
    public function __construct(public readonly LINEMessagingAPIResponseDto $response)
    {
        parent::__construct(
            "LINE rejected the notification push with HTTP status {$response->status}.",
            $response->status,
            $response->data,
        );
    }
}
