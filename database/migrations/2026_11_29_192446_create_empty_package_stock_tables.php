<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('plate', 16);
            $table->unique(['company_id', 'plate']);
        });

        Schema::create('empty_package_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('deposit_package_id')->constrained();
            $table->foreignId('from_warehouse_id')->nullable()->constrained('warehouses');
            $table->foreignId('from_vehicle_id')->nullable()->constrained('vehicles');
            $table->foreignId('to_warehouse_id')->nullable()->constrained('warehouses');
            $table->foreignId('to_vehicle_id')->nullable()->constrained('vehicles');
            $table->enum('kind', ['opening', 'transfer']);
            $table->enum('package_condition', ['intact', 'damaged']);
            $table->unsignedInteger('quantity');
            $table->uuid('operation_id');
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            foreach (['from_warehouse_id', 'from_vehicle_id', 'to_warehouse_id', 'to_vehicle_id'] as $location) {
                $table->index(['company_id', $location, 'deposit_package_id', 'package_condition'], 'epm_'.$location.'_stock_index');
            }
        });

        Schema::table('deposit_returns', function (Blueprint $table): void {
            $table->index(['company_id', 'warehouse_id', 'deposit_package_id', 'damaged'], 'deposit_returns_empty_stock_index');
        });
    }

    public function down(): void
    {
        Schema::table('deposit_returns', function (Blueprint $table): void {
            $table->dropIndex('deposit_returns_empty_stock_index');
        });
        Schema::dropIfExists('empty_package_movements');
        Schema::dropIfExists('vehicles');
    }
};
