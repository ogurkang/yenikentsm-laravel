<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_price_bands', function (Blueprint $table): void {
            $table->foreignId('product_price_id')->constrained();
            $table->unsignedInteger('starts_at');
            $table->decimal('amount', 12, 2);
            $table->primary(['product_price_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_bands');
    }
};
