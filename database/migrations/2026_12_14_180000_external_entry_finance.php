<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_event_entries', function (Blueprint $t) {
            $t->integer('races')->nullable();
            $t->integer('starts')->nullable();
            $t->integer('relays')->nullable();
        });
        Schema::create('external_entry_receipts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('entry_id')->constrained('external_event_entries');
            $t->foreignUuid('financial_entry_id')->nullable()->unique()->constrained('financial_entries')->nullOnDelete();
            $t->string('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_entry_receipts');
        Schema::table('external_event_entries', fn (Blueprint $t) => $t->dropColumn(['races', 'starts', 'relays']));
    }
};
