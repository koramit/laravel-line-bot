<?php

namespace Koramit\LaravelLINEBot\Exceptions;

class LINEVerificationAttemptLimitExceeded extends InvalidLINEBotVerifyCode
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Too many failed LINE verification attempts.');
    }
}
