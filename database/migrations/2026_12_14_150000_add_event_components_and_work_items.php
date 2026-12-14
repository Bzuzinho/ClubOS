<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->json('componentes')->nullable();
        });
        Schema::create('event_work_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $table->string('component', 32);
            $table->string('title', 200);
            $table->string('responsible', 100)->nullable();
            $table->date('due_on')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('updated_by');
            $table->timestamps();
            $table->index(['event_id', 'component']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_work_items');
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('componentes'));
    }
};
