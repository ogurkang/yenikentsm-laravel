<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->uuid('operation_id');
            $table->string('request_hash', 64);
            $table->date('delivered_on');
            $table->unsignedBigInteger('net_cents');
            $table->unsignedBigInteger('gross_cents');
            $table->decimal('cost', 22, 6);
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->string('note', 500)->nullable();
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['order_id', 'id']);
        });

        Schema::create('order_delivery_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_delivery_id')->constrained();
            $table->foreignId('order_line_id')->constrained();
            $table->foreignId('stock_movement_id')->unique()->constrained('stock_movements');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('net_cents');
            $table->unsignedBigInteger('gross_cents');
            $table->unique(['order_delivery_id', 'order_line_id'], 'delivery_lines_order_line_unique');
        });

        Schema::create('order_deposit_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('order_delivery_id')->nullable()->unique()->constrained();
            $table->foreignId('deposit_return_id')->nullable()->unique()->constrained();
            $table->unsignedBigInteger('amount_cents');
            $table->date('applied_on');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_deposit_applications');
        Schema::dropIfExists('order_delivery_lines');
        Schema::dropIfExists('order_deliveries');
    }
};
