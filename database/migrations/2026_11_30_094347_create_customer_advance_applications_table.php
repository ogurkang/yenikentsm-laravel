<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_advance_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('order_id')->nullable()->constrained();
            $table->uuid('operation_id');
            $table->string('request_hash', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->date('applied_on');
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id'], 'customer_advance_operation_unique');
            $table->index(['company_id', 'customer_id']);
        });

        Schema::create('customer_advance_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->constrained('customer_advance_applications');
            $table->foreignId('customer_collection_id')->constrained();
            $table->foreignId('order_delivery_id')->constrained();
            $table->unsignedBigInteger('amount_cents');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_advance_allocations');
        Schema::dropIfExists('customer_advance_applications');
    }
};
