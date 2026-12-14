<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wintouch_sync_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('enterprise_id');
            $table->string('resource', 32);
            $table->string('started_by');
            $table->unsignedInteger('offset_rows')->default(0);
            $table->string('page_hash', 64)->nullable();
            $table->unsignedInteger('stored')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['enterprise_id', 'resource']);
        });
        Schema::create('wintouch_sync_rows', function (Blueprint $table) {
            $table->foreignUuid('run_id')->constrained('wintouch_sync_runs')->cascadeOnDelete();
            $table->uuid('remote_id');
            $table->text('encrypted_data');
            $table->primary(['run_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wintouch_sync_rows');
        Schema::dropIfExists('wintouch_sync_runs');
    }
};
