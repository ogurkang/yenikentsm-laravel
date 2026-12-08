<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('name', 120);
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'name']);
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->uuid('operation_id');
            $table->enum('direction', ['in', 'out']);
            $table->unsignedInteger('quantity');
            $table->decimal('cost', 22, 6);
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'warehouse_id', 'product_id', 'id'], 'stock_movement_item_index');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_movement_warehouse_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'product_id'], 'stock_movement_product_fk')->references(['company_id', 'id'])->on('products');
        });

        Schema::create('stock_layers', function (Blueprint $table): void {
            $table->foreignId('receipt_id')->primary()->constrained('stock_movements');
            $table->unsignedInteger('remaining');
            $table->decimal('unit_cost', 12, 6);
        });

        Schema::create('stock_allocations', function (Blueprint $table): void {
            $table->foreignId('issue_id')->constrained('stock_movements');
            $table->unsignedBigInteger('receipt_id');
            $table->foreign('receipt_id')->references('receipt_id')->on('stock_layers');
            $table->unsignedInteger('quantity');
            $table->primary(['issue_id', 'receipt_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_allocations');
        Schema::dropIfExists('stock_layers');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('warehouses');
    }
};
