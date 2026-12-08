<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedSmallInteger('delivery_sequence')->nullable()->after('delivery_run_id');
            $table->index(['delivery_run_id', 'delivery_sequence'], 'orders_delivery_sequence_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_delivery_sequence_index');
            $table->dropColumn('delivery_sequence');
        });
    }
};
