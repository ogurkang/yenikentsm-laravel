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
        Schema::create('supplier_opening_balances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('supplier_id');
            $table->uuid('operation_id');
            $table->bigInteger('signed_cents');
            $table->date('opening_date');
            $table->string('reason', 500);
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'supplier_id'], 'supplier_opening_supplier_unique');
            $table->unique(['company_id', 'operation_id'], 'supplier_opening_operation_unique');
            $table->foreign(['company_id', 'supplier_id'], 'supplier_opening_supplier_fk')->references(['company_id', 'id'])->on('suppliers');
        });
        foreach (['supplier_payments', 'supplier_advance_applications'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('opening_allocation_cents')->default(0);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['supplier_payments', 'supplier_advance_applications'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('opening_allocation_cents');
            });
        }
        Schema::dropIfExists('supplier_opening_balances');
    }
};
