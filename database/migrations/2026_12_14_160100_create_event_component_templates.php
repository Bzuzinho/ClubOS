<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_component_templates', function (Blueprint $table) {
            $table->string('name', 80)->primary();
            $table->json('components');
        });
        Schema::create('event_component_defaults', function (Blueprint $table) {
            $table->foreignUuid('event_type_id')->primary()->constrained('event_types')->cascadeOnDelete();
            $table->string('template', 80);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_component_defaults');
        Schema::dropIfExists('event_component_templates');
    }
};
