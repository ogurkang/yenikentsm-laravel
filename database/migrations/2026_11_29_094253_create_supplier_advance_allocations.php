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
        Schema::create('supplier_advance_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('supplier_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->string('note', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'supplier_id', 'id'], 'supplier_advance_account_index');
            $table->foreign(['company_id', 'supplier_id'], 'supplier_advance_supplier_fk')->references(['company_id', 'id'])->on('suppliers');
        });
        Schema::create('supplier_advance_allocations', function (Blueprint $table): void {
            $table->foreignId('application_id')->constrained('supplier_advance_applications');
            $table->foreignId('purchase_id')->constrained('stock_purchases');
            $table->unsignedBigInteger('amount_cents');
            $table->primary(['application_id', 'purchase_id'], 'supplier_advance_allocation_pk');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_advance_allocations');
        Schema::dropIfExists('supplier_advance_applications');
    }
};
