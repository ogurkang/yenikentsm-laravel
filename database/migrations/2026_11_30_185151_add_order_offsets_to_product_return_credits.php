<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_product_return_credits', function (Blueprint $table): void {
            $table->foreignId('offset_order_id')->nullable()->constrained('orders', indexName: 'product_return_offset_order_fk');
            $table->unsignedBigInteger('offset_cents')->default(0);
        });

        Schema::create('order_product_return_offset_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('credit_id')->constrained('order_product_return_credits', indexName: 'return_offset_credit_fk');
            $table->foreignId('order_delivery_id')->constrained(indexName: 'return_offset_delivery_fk');
            $table->unsignedBigInteger('amount_cents');
            $table->date('applied_on');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_product_return_offset_applications');
        Schema::table('order_product_return_credits', function (Blueprint $table): void {
            $table->dropForeign('product_return_offset_order_fk');
            $table->dropColumn(['offset_order_id', 'offset_cents']);
        });
    }
};
