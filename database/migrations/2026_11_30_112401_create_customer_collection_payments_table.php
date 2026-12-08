<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_collection_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_collection_id')->constrained();
            $table->foreignId('account_id')->constrained('treasury_accounts');
            $table->unsignedBigInteger('amount_cents');
            $table->unique(['customer_collection_id', 'account_id'], 'collection_payment_account_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('customer_collection_payments')->exists()) {
            throw new LogicException('Split collection payments must be preserved before rolling back.');
        }

        Schema::dropIfExists('customer_collection_payments');
    }
};
