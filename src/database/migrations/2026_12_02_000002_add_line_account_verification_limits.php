<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Koramit\LaravelLINEBot\Support\UserIdColumn;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('line_user_profiles', function (Blueprint $table) {
            $table->dateTime('verify_code_expires_at')->nullable();
        });

        // Earlier codes have no issue time, and their values may be duplicated.
        DB::table('line_user_profiles')->whereNotNull('verify_code')->update(['verify_code' => null]);

        Schema::table('line_user_profiles', function (Blueprint $table) {
            $table->unique('verify_code');
        });

        Schema::create('line_verification_failures', function (Blueprint $table) {
            $table->id();
            UserIdColumn::add($table);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedBigInteger('failed_at');
            $table->index(['user_id', 'failed_at']);
        });
    }

    public function down(): void
    {
        DB::table('line_user_profiles')->whereNotNull('verify_code')->update(['verify_code' => null]);
        Schema::dropIfExists('line_verification_failures');

        Schema::table('line_user_profiles', function (Blueprint $table) {
            $table->dropUnique(['verify_code']);
            $table->dropColumn('verify_code_expires_at');
        });
    }
};
