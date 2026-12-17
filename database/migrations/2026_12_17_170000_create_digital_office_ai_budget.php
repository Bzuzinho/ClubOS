<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_office_budget_guard', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
        });
        DB::table('digital_office_budget_guard')->insert(['id' => 1]);

        Schema::create('digital_office_budget_reservations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('period', 7);
            $table->unsignedBigInteger('reserved_micros');
            $table->unsignedBigInteger('actual_micros')->nullable();
            $table->string('status', 16);
            $table->timestamp('created_at');
            $table->timestamp('closed_at')->nullable();
            $table->index(['period', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_office_budget_reservations');
        Schema::dropIfExists('digital_office_budget_guard');
    }
};
