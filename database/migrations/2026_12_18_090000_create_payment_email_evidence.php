<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_email_evidence', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('mailbox', 254);
            $table->string('provider_id', 128);
            $table->timestamp('received_at');
            $table->text('subject')->nullable();
            $table->longText('raw_message')->nullable();
            $table->string('raw_sha256', 64)->nullable();
            $table->text('proof')->nullable();
            $table->string('proof_fingerprint', 64)->nullable()->index();
            $table->string('status', 40)->index();
            $table->string('reason', 60)->nullable();
            $table->uuid('candidate_bank_statement_id')->nullable()->index();
            $table->uuid('settled_payment_id')->nullable()->unique();
            $table->timestamps();
            $table->unique(['mailbox', 'provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_email_evidence');
    }
};
