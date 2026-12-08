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
        Schema::create('stock_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->uuid('operation_id');
            $table->unsignedInteger('counted_quantity');
            $table->bigInteger('expected_quantity');
            $table->unsignedBigInteger('last_movement_id');
            $table->unsignedBigInteger('approved_shortages');
            $table->string('reason', 500)->nullable();
            $table->foreignId('counted_by')->constrained('users');
            $table->dateTime('counted_at', 6);
            $table->enum('decision', ['approved', 'rejected'])->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->decimal('adjustment_unit_cost', 12, 6)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at', 6)->nullable();
            $table->foreignId('movement_id')->nullable()->unique()->constrained('stock_movements');
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'warehouse_id', 'id'], 'stock_count_warehouse_index');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_count_warehouse_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'product_id'], 'stock_count_product_fk')->references(['company_id', 'id'])->on('products');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_counts');
    }
};
