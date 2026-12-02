<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('line_user_profiles')->whereRaw('length(verify_code) > ?', [12])->exists()) {
            throw new RuntimeException('Cannot limit verify_code to 12 characters while longer codes exist.');
        }

        Schema::table('line_user_profiles', function (Blueprint $table) {
            $table->string('verify_code', 12)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Keep the expanded capacity: shrinking could truncate existing codes,
        // and the wider column remains compatible with earlier package versions.
    }
};
