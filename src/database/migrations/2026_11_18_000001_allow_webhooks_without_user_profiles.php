<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_bot_chat_logs', function (Blueprint $table) {
            $table->dropForeign(['line_user_profile_id']);
        });

        Schema::table('line_bot_chat_logs', function (Blueprint $table) {
            $table->unsignedInteger('line_user_profile_id')->nullable()->change();
            $table->string('source_type')->nullable();
            $table->string('group_id', 33)->nullable();
            $table->string('room_id', 33)->nullable();
        });

        Schema::table('line_bot_chat_logs', function (Blueprint $table) {
            $table->foreign('line_user_profile_id')->references('id')->on('line_user_profiles');
        });
    }

    public function down(): void
    {
        if (DB::table('line_bot_chat_logs')->whereNull('line_user_profile_id')->exists()) {
            throw new RuntimeException('Cannot require a profile while chat logs without a profile exist.');
        }

        Schema::table('line_bot_chat_logs', function (Blueprint $table) {
            $table->dropForeign(['line_user_profile_id']);
        });

        Schema::table('line_bot_chat_logs', function (Blueprint $table) {
            $table->unsignedInteger('line_user_profile_id')->nullable(false)->change();
            $table->dropColumn(['source_type', 'group_id', 'room_id']);
        });

        Schema::table('line_bot_chat_logs', function (Blueprint $table) {
            $table->foreign('line_user_profile_id')->references('id')->on('line_user_profiles');
        });
    }
};
