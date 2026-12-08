<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_pos_receipt_id')->constrained();
            $table->uuid('operation_id');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users');
            $table->string('requester_name');
            $table->dateTime('requested_at', 6);
            $table->string('decision', 10)->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->string('reviewer_name')->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->foreignId('bank_account_id')->nullable()->constrained('treasury_accounts');
            $table->date('confirmed_on')->nullable();
            $table->string('provider_reference', 64)->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->string('confirmer_name')->nullable();
            $table->dateTime('confirmed_at', 6)->nullable();
            $table->unique(['company_id', 'operation_id']);
            $table->unique(['company_id', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_refunds');
    }
};
