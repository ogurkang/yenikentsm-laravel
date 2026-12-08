<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('vehicle_id')->constrained('vehicles');
            $table->date('service_date');
            $table->string('title', 120);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('note', 500)->nullable();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->timestamps();
            $table->index(['company_id', 'service_date', 'status']);
        });

        Schema::create('delivery_run_distributors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unique(['delivery_run_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_run_distributors');
        Schema::dropIfExists('delivery_runs');
    }
};
