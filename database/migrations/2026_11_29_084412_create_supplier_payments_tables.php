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
        Schema::create('supplier_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('supplier_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->date('payment_date');
            $table->enum('method', ['cash', 'bank']);
            $table->string('reference', 100)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'supplier_id', 'id']);
            $table->foreign(['company_id', 'supplier_id'], 'supplier_payment_supplier_fk')->references(['company_id', 'id'])->on('suppliers');
        });
        Schema::create('supplier_payment_allocations', function (Blueprint $table): void {
            $table->foreignId('payment_id')->constrained('supplier_payments');
            $table->foreignId('purchase_id')->constrained('stock_purchases');
            $table->unsignedBigInteger('amount_cents');
            $table->primary(['payment_id', 'purchase_id'], 'supplier_payment_allocation_pk');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
    }
};
