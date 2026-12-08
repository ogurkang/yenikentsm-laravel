<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_product_pos_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('order_product_return_id')->constrained(indexName: 'product_pos_return_fk');
            $table->foreignId('customer_pos_receipt_id')->constrained(indexName: 'product_pos_receipt_fk');
            $table->unsignedBigInteger('amount_cents');
            $table->string('reason', 500);
            $table->foreignId('approved_by')->constrained('users');
            $table->string('approver_name');
            $table->dateTime('approved_at', 6);
            $table->foreignId('credit_id')->nullable()->unique()->constrained('order_product_return_credits', indexName: 'product_pos_credit_fk');
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->string('canceller_name')->nullable();
            $table->dateTime('cancelled_at', 6)->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->string('provider_reference', 64)->nullable();
            $table->uuid('operation_id');
            $table->unique(['company_id', 'operation_id']);
            $table->unique(['company_id', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_product_pos_refunds');
    }
};
