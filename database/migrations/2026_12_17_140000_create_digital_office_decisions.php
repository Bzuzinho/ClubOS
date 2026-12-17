<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digital_office_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('run_id')->unique()->constrained('digital_office_runs')->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('status', 24)->default('pending');
            $table->uuid('declared_reviewer_id')->nullable();
            $table->string('review_reason', 40)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_office_decisions');
    }
};
