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
                $table->enum('loss_type', ['damage', 'waste'])->nullable();
                $table->string('loss_reason', 500)->nullable();
                $table->foreignId('loss_actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('loss_actor_name')->nullable();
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
                $table->dropForeign(['loss_actor_id']);
            });
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->dropColumn(['loss_type', 'loss_reason', 'loss_actor_id', 'loss_actor_name']);
            });
        });
    }
};
