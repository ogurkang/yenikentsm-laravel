<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_product_pos_refunds', function (Blueprint $table): void {
            $table->unsignedBigInteger('debt_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('order_product_pos_refunds', function (Blueprint $table): void {
            $table->dropColumn('debt_cents');
        });
    }
};
