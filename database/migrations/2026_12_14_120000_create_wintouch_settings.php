<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wintouch_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->text('encrypted_key')->nullable();
            $table->uuid('enterprise_id')->nullable();
            $table->string('enterprise_code', 64)->nullable();
            $table->string('version', 4);
            $table->string('updated_by');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wintouch_settings');
    }
};
