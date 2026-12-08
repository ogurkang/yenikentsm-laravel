<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_addresses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained();
            $table->string('label', 80);
            $table->string('province', 80);
            $table->string('district', 80);
            $table->string('neighborhood', 120)->nullable();
            $table->string('street', 160)->nullable();
            $table->string('building', 30)->nullable();
            $table->string('unit', 30)->nullable();
            $table->text('directions')->nullable();
            $table->text('delivery_note')->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_addresses');
    }
};
