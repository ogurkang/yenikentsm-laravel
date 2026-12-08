<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_packages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('name', 120);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('deposit_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('deposit_package_id')->constrained();
            $table->foreignId('account_id')->nullable()->constrained('treasury_accounts');
            $table->uuid('treasury_operation_id')->nullable();
            $table->uuid('operation_id');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_cents');
            $table->date('issued_on');
            $table->foreignId('actor_id')->constrained('users');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'customer_id', 'deposit_package_id', 'issued_on', 'id'], 'deposit_issues_fifo_index');
        });

        Schema::create('deposit_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('deposit_package_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->uuid('operation_id');
            $table->unsignedInteger('quantity');
            $table->date('received_on');
            $table->boolean('damaged');
            $table->string('reason', 500)->nullable();
            $table->foreignId('received_by')->constrained('users');
            $table->dateTime('recorded_at', 6);
            $table->foreignId('account_id')->nullable()->constrained('treasury_accounts');
            $table->uuid('treasury_operation_id')->nullable();
            $table->string('decision', 10)->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at', 6)->nullable();
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'customer_id', 'deposit_package_id', 'decision', 'id'], 'deposit_returns_queue_index');
        });

        Schema::create('deposit_return_allocations', function (Blueprint $table): void {
            $table->foreignId('deposit_return_id')->constrained('deposit_returns');
            $table->foreignId('deposit_issue_id')->constrained('deposit_issues');
            $table->unsignedInteger('quantity');
            $table->primary(['deposit_return_id', 'deposit_issue_id'], 'deposit_return_allocations_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_return_allocations');
        Schema::dropIfExists('deposit_returns');
        Schema::dropIfExists('deposit_issues');
        Schema::dropIfExists('deposit_packages');
    }
};
