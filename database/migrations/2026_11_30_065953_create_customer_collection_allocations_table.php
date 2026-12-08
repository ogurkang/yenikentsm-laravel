<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_collection_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_collection_id')->constrained();
            $table->foreignId('order_delivery_id')->constrained();
            $table->unsignedBigInteger('amount_cents');
            $table->unique(['customer_collection_id', 'order_delivery_id'], 'customer_collection_delivery_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_collection_allocations');
    }
};
