<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_office_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('agent_key', 100);
            $table->string('mode', 32);
            $table->string('decision', 40);
            $table->unsignedSmallInteger('sample_limit');
            $table->unsignedInteger('external_calls')->default(0);
            $table->json('metrics');
            $table->timestamp('started_at');
            $table->timestamp('finished_at');
            $table->index(['agent_key', 'finished_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_office_runs');
    }
};
