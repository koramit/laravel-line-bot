<?php

namespace Koramit\LaravelLINEBot\DTOs;

readonly class LINEMessagingAPIResponseDto
{
    public function __construct(
        public int $status,
        public ?string $lineRequestId,
        public array $data,
        public ?string $body,
        public ?string $lineAcceptedRequestId = null,
    ) {}

    public function isAccepted(): bool
    {
        return ($this->status >= 200 && $this->status < 300)
            || ($this->status === 409 && $this->lineAcceptedRequestId !== null && $this->lineAcceptedRequestId !== '');
    }
}
