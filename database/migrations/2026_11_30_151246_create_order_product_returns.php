<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_product_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('order_delivery_line_id')->constrained();
            $table->uuid('operation_id');
            $table->unsignedInteger('quantity');
            $table->string('condition', 10);
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users');
            $table->string('requester_name');
            $table->dateTime('requested_at', 6);
            $table->string('decision', 10)->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->string('reviewer_name')->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->unique(['company_id', 'operation_id']);
            $table->index(['order_delivery_line_id', 'decision']);
        });

        Schema::create('order_product_return_movements', function (Blueprint $table): void {
            $table->foreignId('order_product_return_id')->constrained(indexName: 'product_return_movement_return_fk');
            $table->foreignId('original_receipt_id')->constrained('stock_movements', indexName: 'product_return_movement_receipt_fk');
            $table->foreignId('stock_movement_id')->unique('product_return_movement_unique')->constrained(indexName: 'product_return_movement_stock_fk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_product_return_movements');
        Schema::dropIfExists('order_product_returns');
    }
};
