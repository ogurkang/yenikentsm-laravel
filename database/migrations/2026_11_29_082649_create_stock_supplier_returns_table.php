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
        Schema::create('stock_supplier_returns', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('purchase_id');
            $table->unsignedBigInteger('receipt_movement_id');
            $table->uuid('operation_id');
            $table->unsignedInteger('quantity');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users');
            $table->dateTime('requested_at', 6);
            $table->enum('decision', ['approved', 'rejected'])->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at', 6)->nullable();
            $table->foreignId('movement_id')->nullable()->unique()->constrained('stock_movements');
            $table->unique(['purchase_id', 'operation_id']);
            $table->index(['purchase_id', 'id']);
            $table->index(['purchase_id', 'receipt_movement_id', 'decision'], 'supplier_return_line_decision_index');
            $table->foreign(['purchase_id', 'receipt_movement_id'], 'supplier_return_purchase_line_fk')
                ->references(['purchase_id', 'movement_id'])->on('stock_purchase_lines');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_supplier_returns');
    }
};
