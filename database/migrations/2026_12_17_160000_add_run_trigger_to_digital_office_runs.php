<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_office_runs', function (Blueprint $table): void {
            $table->string('trigger_channel', 24)->nullable();
            $table->uuid('triggered_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('digital_office_runs', function (Blueprint $table): void {
            $table->dropColumn(['trigger_channel', 'triggered_by']);
        });
    }
};
