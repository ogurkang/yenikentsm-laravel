<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->string('delivery_region', 100)->nullable()->after('district');
            $table->index(['customer_id', 'delivery_region']);
        });
        Schema::table('delivery_runs', function (Blueprint $table): void {
            $table->string('delivery_region', 100)->nullable()->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_runs', function (Blueprint $table): void {
            $table->dropColumn('delivery_region');
        });
        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->dropIndex(['customer_id', 'delivery_region']);
            $table->dropColumn('delivery_region');
        });
    }
};
