<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->uuid('operation_id');
            $table->string('request_hash', 64);
            $table->string('status', 16)->default('accepted');
            $table->string('channel', 16);
            $table->string('price_channel', 16);
            $table->unsignedBigInteger('total_cents');
            $table->string('note', 500)->nullable();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'customer_id', 'id'], 'orders_customer_index');
        });

        Schema::create('order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_price_id')->constrained('product_prices');
            $table->string('product_name');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('net_cents');
            $table->decimal('vat_rate', 5, 2);
            $table->unsignedBigInteger('gross_cents');
            $table->unique(['order_id', 'product_id']);
        });

        Schema::table('deposit_returns', function (Blueprint $table): void {
            $table->foreignId('order_id')->nullable()->constrained();
            $table->unsignedBigInteger('order_offset_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('deposit_returns', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn('order_offset_cents');
        });
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
    }
};
