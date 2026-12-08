<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_product_return_credits', function (Blueprint $table): void {
            $table->unsignedBigInteger('payout_cents')->default(0);
            $table->foreignId('payout_account_id')->nullable()->constrained('treasury_accounts', indexName: 'product_return_payout_account_fk');
            $table->string('payout_reference', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_product_return_credits', function (Blueprint $table): void {
            $table->dropForeign('product_return_payout_account_fk');
            $table->dropColumn(['payout_cents', 'payout_account_id', 'payout_reference']);
        });
    }
};
