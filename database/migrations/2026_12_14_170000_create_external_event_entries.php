<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_parties', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 10);
            $t->string('name', 150);
            $t->string('reference', 50)->nullable();
            $t->string('identity_hash', 64)->unique();
            $t->timestamps();
        });
        Schema::create('external_event_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $t->foreignUuid('party_id')->constrained('external_parties');
            $t->foreignUuid('club_id')->nullable()->constrained('external_parties');
            $t->timestamp('cancelled_at')->nullable();
            $t->string('updated_by');
            $t->timestamps();
            $t->unique(['event_id', 'party_id']);
        });
        Schema::create('event_document_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('event_id')->constrained('events')->restrictOnDelete();
            $t->foreignUuid('entry_id')->nullable()->constrained('external_event_entries');
            $t->foreignUuid('sponsor_id')->nullable()->constrained('sponsors');
            $t->uuid('enterprise_id');
            $t->uuid('remote_id');
            $t->string('resource', 32);
            $t->string('category', 24);
            $t->string('created_by');
            $t->timestamps();
            $t->unique(['enterprise_id', 'resource', 'remote_id'], 'event_remote_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_document_links');
        Schema::dropIfExists('external_event_entries');
        Schema::dropIfExists('external_parties');
    }
};
