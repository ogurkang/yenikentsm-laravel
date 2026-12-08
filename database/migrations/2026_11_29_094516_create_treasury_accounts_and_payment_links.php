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
        Schema::create('treasury_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->enum('method', ['cash', 'bank']);
            $table->string('name', 120);
            $table->unique(['company_id', 'method', 'name'], 'treasury_account_name_unique');
            $table->unique(['company_id', 'id']);
        });
        Schema::table('supplier_payments', function (Blueprint $table): void {
            $table->unique(['company_id', 'id'], 'supplier_payment_company_id_unique');
        });
        Schema::create('supplier_payment_treasury_links', function (Blueprint $table): void {
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('payment_id')->primary();
            $table->unsignedBigInteger('account_id');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->foreign(['company_id', 'payment_id'], 'supplier_treasury_payment_fk')->references(['company_id', 'id'])->on('supplier_payments');
            $table->foreign(['company_id', 'account_id'], 'supplier_treasury_account_fk')->references(['company_id', 'id'])->on('treasury_accounts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_treasury_links');
        Schema::table('supplier_payments', function (Blueprint $table): void {
            $table->dropUnique('supplier_payment_company_id_unique');
        });
        Schema::dropIfExists('treasury_accounts');
    }
};
