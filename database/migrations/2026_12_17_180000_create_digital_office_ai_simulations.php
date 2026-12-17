<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_office_ai_simulations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('triggered_by');
            $table->string('scenario', 32);
            $table->string('provider_version', 32);
            $table->string('tariff_version', 32);
            $table->string('decision', 40);
            $table->unsignedSmallInteger('sample');
            $table->unsignedSmallInteger('comparable');
            $table->unsignedSmallInteger('disagreements');
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->unsignedBigInteger('maximum_micros');
            $table->unsignedBigInteger('hypothetical_micros');
            $table->timestamp('created_at');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_office_ai_simulations');
    }
};
