<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_product_return_credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_product_return_id')->unique('product_return_credit_unique')
                ->constrained(indexName: 'product_return_credit_return_fk');
            $table->unsignedBigInteger('amount_cents');
            $table->date('credited_on');
            $table->string('reason', 500);
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_product_return_credits');
    }
};
