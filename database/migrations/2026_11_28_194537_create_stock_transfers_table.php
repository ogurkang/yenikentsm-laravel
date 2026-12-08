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
        Schema::create('stock_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('destination_id');
            $table->unsignedBigInteger('product_id');
            $table->uuid('operation_id');
            $table->unsignedInteger('quantity');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['company_id', 'operation_id']);
            $table->unique(['company_id', 'id']);
            $table->foreign(['company_id', 'source_id'], 'transfer_source_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'destination_id'], 'transfer_destination_fk')->references(['company_id', 'id'])->on('warehouses');
            $table->foreign(['company_id', 'product_id'], 'transfer_product_fk')->references(['company_id', 'id'])->on('products');
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('transfer_id')->nullable();
            $table->foreign(['company_id', 'transfer_id'], 'stock_movement_transfer_fk')->references(['company_id', 'id'])->on('stock_transfers');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropForeign('stock_movement_transfer_fk');
        });
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropColumn('transfer_id');
        });
        Schema::dropIfExists('stock_transfers');
    }
};
