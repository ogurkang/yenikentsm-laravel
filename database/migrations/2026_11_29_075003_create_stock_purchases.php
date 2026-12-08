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
        Schema::create('stock_purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('supplier_id');
            $table->uuid('operation_id');
            $table->string('document_number', 100);
            $table->date('document_date');
            $table->date('due_date')->nullable();
            $table->char('request_hash', 64);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->unique(['company_id', 'supplier_id', 'document_number'], 'stock_purchase_supplier_document');
            $table->index(['company_id', 'warehouse_id', 'id'], 'stock_purchase_warehouse_index');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_purchase_warehouse_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'supplier_id'], 'stock_purchase_supplier_fk')->references(['company_id', 'id'])->on('suppliers');
        });
        Schema::create('stock_purchase_lines', function (Blueprint $table): void {
            $table->foreignId('purchase_id')->constrained('stock_purchases');
            $table->foreignId('movement_id')->unique()->constrained('stock_movements');
            $table->decimal('unit_price', 12, 6);
            $table->decimal('unit_discount', 12, 6);
            $table->decimal('unit_extra_cost', 12, 6);
            $table->decimal('vat_rate', 5, 2);
            $table->primary(['purchase_id', 'movement_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_purchase_lines');
        Schema::dropIfExists('stock_purchases');
    }
};
