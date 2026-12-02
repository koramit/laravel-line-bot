<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Koramit\LaravelLINEBot\Enums\LINEWebhookEventStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('line_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('webhook_event_id', 26)->unique();
            $table->json('payload');
            $table->unsignedTinyInteger('status')->default(LINEWebhookEventStatus::PENDING->value);
            $table->unsignedInteger('attempts')->default(0);
            $table->uuid('processing_token')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->foreignId('chat_log_id')->nullable()->constrained('line_bot_chat_logs');
            $table->timestamps();
            $table->index(['status', 'claimed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('line_webhook_events');
    }
};
