<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('order_line_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('order_line_id')->constrained();
            $table->uuid('operation');
            $table->string('request_hash', 64);
            $table->string('product_name');
            $table->unsignedInteger('previous_quantity');
            $table->unsignedInteger('cancelled_quantity');
            $table->unsignedInteger('new_quantity');
            $table->unsignedBigInteger('previous_gross_cents');
            $table->unsignedBigInteger('new_gross_cents');
            $table->string('reason', 500);
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['order_id', 'operation']);
            $table->index(['order_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_line_cancellations');
    }
};
