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
        Schema::create('customer_opening_balances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('customer_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->bigInteger('signed_cents');
            $table->date('opening_date');
            $table->string('reason', 500);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'customer_id'], 'customer_opening_customer_unique');
            $table->unique(['company_id', 'operation_id'], 'customer_opening_operation_unique');
            $table->foreign(['company_id', 'customer_id'], 'customer_opening_customer_fk')->references(['company_id', 'id'])->on('customers');
        });
        Schema::create('customer_collections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('account_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->date('collection_date');
            $table->string('reference', 100)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id'], 'customer_collection_operation_unique');
            $table->index(['company_id', 'customer_id', 'collection_date'], 'customer_collection_customer_date');
            $table->index(['company_id', 'account_id', 'collection_date'], 'customer_collection_account_date');
            $table->foreign(['company_id', 'customer_id'], 'customer_collection_customer_fk')->references(['company_id', 'id'])->on('customers');
            $table->foreign(['company_id', 'account_id'], 'customer_collection_account_fk')->references(['company_id', 'id'])->on('treasury_accounts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_collections');
        Schema::dropIfExists('customer_opening_balances');
    }
};
