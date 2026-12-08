<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('delivery_run_id')->nullable()->after('status')->constrained('delivery_runs')->nullOnDelete();
            $table->string('delivery_status', 20)->default('unassigned')->after('delivery_run_id');
            $table->index(['company_id', 'delivery_run_id', 'delivery_status'], 'orders_delivery_plan_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_delivery_plan_index');
            $table->dropConstrainedForeignId('delivery_run_id');
            $table->dropColumn('delivery_status');
        });
    }
};
