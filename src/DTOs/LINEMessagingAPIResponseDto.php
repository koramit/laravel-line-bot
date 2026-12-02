<?php

namespace Koramit\LaravelLINEBot\DTOs;

use Koramit\LaravelLINEBot\Enums\LINEEventType;

readonly class LINEMessagingAPIResponseDto
{
    public function __construct(
        public int $status,
        public ?string $lineRequestId,
        public array $data,
        public ?string $body,
        public ?string $lineAcceptedRequestId = null,
        public ?LINEEventType $sendingMethod = null,
    ) {}

    public function withSendingMethod(LINEEventType $sendingMethod): self
    {
        return new self(
            $this->status,
            $this->lineRequestId,
            $this->data,
            $this->body,
            $this->lineAcceptedRequestId,
            $sendingMethod,
        );
    }

    public function isAccepted(): bool
    {
        return ($this->status >= 200 && $this->status < 300)
            || ($this->status === 409 && $this->lineAcceptedRequestId !== null && $this->lineAcceptedRequestId !== '');
    }
}
