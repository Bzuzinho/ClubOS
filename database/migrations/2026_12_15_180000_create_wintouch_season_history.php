<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('wintouch_season_history', function (Blueprint $table) {
            $table->uuid('enterprise_id')->primary();
            $table->string('digest', 64);
            $table->longText('encrypted_data');
            $table->string('created_by');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wintouch_season_history');
    }
};
