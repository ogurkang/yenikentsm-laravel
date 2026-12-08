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
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedInteger('critical_stock_threshold')->nullable();
        });
        Schema::create('warehouse_stock_thresholds', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('threshold');
            $table->primary(['company_id', 'warehouse_id', 'product_id'], 'warehouse_stock_threshold_pk');
            $table->foreign(['company_id', 'warehouse_id'], 'threshold_warehouse_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'product_id'], 'threshold_product_fk')->references(['company_id', 'id'])->on('products');
        });
        Schema::create('stock_threshold_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->unsignedInteger('previous_threshold')->nullable();
            $table->unsignedInteger('new_threshold')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->index(['company_id', 'warehouse_id', 'product_id', 'id'], 'threshold_history_record_index');
            $table->foreign(['company_id', 'warehouse_id'], 'threshold_history_warehouse_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'product_id'], 'threshold_history_product_fk')->references(['company_id', 'id'])->on('products');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_threshold_history');
        Schema::dropIfExists('warehouse_stock_thresholds');
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('critical_stock_threshold');
        });
    }
};
