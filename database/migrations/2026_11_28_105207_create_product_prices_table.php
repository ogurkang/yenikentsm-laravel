<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_prices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_id');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->enum('price_type', ['general', 'retail', 'wholesale']);
            $table->decimal('amount', 12, 2);
            $table->dateTime('effective_at', 6);
            $table->index(['company_id', 'product_id', 'id']);
            $table->index(['company_id', 'product_id', 'price_type', 'effective_at', 'id'], 'product_prices_effective_index');
            $table->foreign(['company_id', 'product_id'])->references(['company_id', 'id'])->on('products');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_prices');
    }
};
