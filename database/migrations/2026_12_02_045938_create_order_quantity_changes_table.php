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
        Schema::create('order_quantity_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('order_line_id')->constrained();
            $table->string('product_name');
            foreach (['previous', 'new'] as $prefix) {
                $table->unsignedInteger($prefix.'_quantity');
                $table->unsignedBigInteger($prefix.'_gross_cents');
            }
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->index(['order_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_quantity_changes');
    }
};
