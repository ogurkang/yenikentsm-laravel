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
        Schema::table('company_memberships', function (Blueprint $table): void {
            $table->boolean('is_owner')->default(false);
        });
        Schema::create('stock_shortage_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->uuid('operation_id');
            $table->unsignedInteger('quantity');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users');
            $table->dateTime('requested_at', 6);
            $table->enum('decision', ['approved', 'rejected'])->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at', 6)->nullable();
            $table->foreignId('movement_id')->nullable()->unique()->constrained('stock_movements');
            $table->foreignId('settled_by')->nullable()->constrained('users');
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'warehouse_id', 'product_id', 'decision', 'movement_id'], 'stock_shortage_item_index');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_shortage_warehouse_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'product_id'], 'stock_shortage_product_fk')->references(['company_id', 'id'])->on('products');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_shortage_requests');
        Schema::table('company_memberships', function (Blueprint $table): void {
            $table->dropColumn('is_owner');
        });
    }
};
