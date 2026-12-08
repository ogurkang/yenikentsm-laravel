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
        Schema::table('orders', function (Blueprint $table) {
            $table->json('pricing_context')->nullable();
        });
        Schema::create('product_vat_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->decimal('previous_rate', 5, 2);
            $table->dateTime('changed_at', 6);
            $table->index(['product_id', 'changed_at']);
        });
        Schema::create('order_line_additions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('order_line_id')->constrained();
            $table->uuid('operation');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('gross_cents');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['order_id', 'operation']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_line_additions');
        Schema::dropIfExists('product_vat_changes');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('pricing_context'));
    }
};
