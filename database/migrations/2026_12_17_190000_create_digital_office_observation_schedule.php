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
        Schema::table('digital_office_runs', function (Blueprint $table): void {
            $table->date('scheduled_for')->nullable();
            $table->unique(['agent_key', 'scheduled_for'], 'digital_office_runs_agent_scheduled_unique');
        });
        Schema::create('digital_office_schedule_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->uuid('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        DB::table('digital_office_schedule_settings')->insert(['id' => 1, 'enabled' => false]);
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_office_schedule_settings');
        Schema::table('digital_office_runs', function (Blueprint $table): void {
            $table->dropUnique('digital_office_runs_agent_scheduled_unique');
            $table->dropColumn('scheduled_for');
        });
    }
};
