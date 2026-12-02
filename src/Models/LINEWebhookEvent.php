<?php

namespace Koramit\LaravelLINEBot\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Koramit\LaravelLINEBot\Enums\LINEWebhookEventStatus;

class LINEWebhookEvent extends Model
{
    protected $table = 'line_webhook_events';

    protected $fillable = ['webhook_event_id', 'payload'];

    protected function casts(): array
    {
        return [
            'status' => LINEWebhookEventStatus::class,
            'payload' => 'array',
            'attempts' => 'integer',
            'claimed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function chatLog(): BelongsTo
    {
        return $this->belongsTo(LINEBotChatLog::class, 'chat_log_id');
    }

    public function scopeRetryable(Builder $query): void
    {
        $expiredAt = now()->subSeconds(max(1, (int) config('line.webhook_processing_timeout_seconds', 300)));

        $query->where(function (Builder $query) use ($expiredAt) {
            $query->whereIn('status', [LINEWebhookEventStatus::PENDING, LINEWebhookEventStatus::FAILED])
                ->orWhere(function (Builder $query) use ($expiredAt) {
                    $query->where('status', LINEWebhookEventStatus::PROCESSING)
                        ->where(function (Builder $query) use ($expiredAt) {
                            $query->whereNull('claimed_at')->orWhere('claimed_at', '<=', $expiredAt);
                        });
                });
        });
    }
}
