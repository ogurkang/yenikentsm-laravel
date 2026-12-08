<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_collections', function (Blueprint $table): void {
            $table->unsignedBigInteger('account_id')->nullable()->change();
        });

        Schema::create('customer_pos_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_collection_id')->unique()->constrained();
            $table->string('terminal', 32);
            $table->string('transaction_reference', 64);
            $table->unique(['company_id', 'terminal', 'transaction_reference'], 'customer_pos_reference_unique');
        });

        Schema::create('pos_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_pos_receipt_id')->unique()->constrained();
            $table->foreignId('bank_account_id')->constrained('treasury_accounts');
            $table->date('settled_on');
            $table->unsignedBigInteger('commission_cents');
            $table->unsignedBigInteger('net_cents');
            $table->string('reference', 100)->nullable();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
        });
    }

    public function down(): void
    {
        if (DB::table('customer_collections')->whereNull('account_id')->exists()) {
            throw new LogicException('POS collections must be preserved before rolling back.');
        }

        Schema::dropIfExists('pos_settlements');
        Schema::dropIfExists('customer_pos_receipts');
        Schema::table('customer_collections', function (Blueprint $table): void {
            $table->unsignedBigInteger('account_id')->nullable(false)->change();
        });
    }
};
