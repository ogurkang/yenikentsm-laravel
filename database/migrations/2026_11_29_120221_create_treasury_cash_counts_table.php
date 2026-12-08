<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('treasury_cash_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('account_id');
            $table->uuid('operation_id');
            $table->date('count_date');
            $table->bigInteger('expected_cents');
            $table->unsignedBigInteger('counted_cents');
            $table->unsignedBigInteger('entry_count');
            $table->string('reason', 500)->nullable();
            $table->foreignId('requested_by')->constrained('users');
            $table->string('requester_name');
            $table->dateTime('requested_at', 6);
            $table->enum('decision', ['matched', 'approved', 'rejected'])->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->string('reviewer_name')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'account_id', 'count_date'], 'treasury_cash_counts_date_index');
            $table->foreign(['company_id', 'account_id'], 'treasury_cash_counts_account_fk')->references(['company_id', 'id'])->on('treasury_accounts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('treasury_cash_counts');
    }
};
