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
        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('name', 120);
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'name']);
        });
        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('category_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->string('description', 500);
            $table->date('expense_date');
            $table->unsignedBigInteger('amount_cents');
            $table->string('actor_name');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'operation_id']);
            $table->foreign(['company_id', 'category_id'], 'expense_company_category_fk')->references(['company_id', 'id'])->on('expense_categories');
        });
        Schema::create('expense_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('expense_id');
            $table->unsignedBigInteger('account_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->date('payment_date');
            $table->string('reference', 100)->nullable();
            $table->string('actor_name');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'account_id', 'payment_date']);
            $table->foreign(['company_id', 'expense_id'], 'expense_payment_expense_fk')->references(['company_id', 'id'])->on('expenses');
            $table->foreign(['company_id', 'account_id'], 'expense_payment_account_fk')->references(['company_id', 'id'])->on('treasury_accounts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('expense_payments');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
