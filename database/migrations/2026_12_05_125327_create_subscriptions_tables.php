<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('frequency', 16);
            $table->json('weekdays')->nullable();
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_order_date');
            $table->string('status', 16)->default('active');
            $table->string('pricing_mode', 16)->default('current');
            $table->string('channel', 16)->default('phone');
            $table->string('price_channel', 16)->default('retail');
            $table->string('delivery_type', 24)->nullable();
            $table->foreignId('address_id')->nullable()->constrained('customer_addresses')->nullOnDelete();
            $table->time('preferred_start')->nullable();
            $table->time('preferred_end')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->timestamps();
            $table->index(['company_id', 'status', 'next_order_date']);
        });

        Schema::create('subscription_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['subscription_id', 'product_id']);
        });

        Schema::create('subscription_occurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->date('order_date');
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['subscription_id', 'order_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscription_occurrences');
        Schema::dropIfExists('subscriptions');
    }
};
