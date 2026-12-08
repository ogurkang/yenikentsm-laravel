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
        Schema::table('stock_movements', function (Blueprint $table) {
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->boolean('is_opening')->default(false);
                $table->string('opening_note', 500)->nullable();
                $table->foreignId('opening_actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('opening_actor_name')->nullable();
            });
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->dropForeign(['opening_actor_id']);
            });
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->dropColumn(['is_opening', 'opening_note', 'opening_actor_id', 'opening_actor_name']);
            });
        });
    }
};
