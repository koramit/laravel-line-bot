<?php

namespace Koramit\LaravelLINEBot\Enums;

enum LINEWebhookEventStatus: int
{
    case PENDING = 1;
    case PROCESSING = 2;
    case COMPLETED = 3;
    case FAILED = 4;
}
