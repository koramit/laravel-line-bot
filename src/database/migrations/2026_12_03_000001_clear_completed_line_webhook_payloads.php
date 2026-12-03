<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Koramit\LaravelLINEBot\Enums\LINEWebhookEventStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_webhook_events', function (Blueprint $table) {
            $table->json('payload')->nullable()->change();
        });

        // The chat log keeps the event; a completed record only needs its ID to detect redelivery.
        DB::table('line_webhook_events')
            ->where('status', LINEWebhookEventStatus::COMPLETED->value)
            ->update(['payload' => null]);
    }

    public function down(): void
    {
        if (DB::table('line_webhook_events')->whereNull('payload')->exists()) {
            throw new RuntimeException('Cannot require an inbox payload while cleared payloads exist.');
        }

        Schema::table('line_webhook_events', function (Blueprint $table) {
            $table->json('payload')->nullable(false)->change();
        });
    }
};
