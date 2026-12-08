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
        Schema::create('treasury_period_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->char('period', 7);
            $table->enum('action', ['closed', 'opened']);
            $table->uuid('operation_id');
            $table->string('reason', 500);
            $table->string('actor_name');
            $table->foreignId('actor_id')->constrained('users');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'period', 'id']);
        });
        Schema::create('treasury_opening_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('opening_id')->constrained('treasury_movements');
            $table->uuid('operation_id');
            $table->bigInteger('previous_cents');
            $table->bigInteger('target_cents');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users');
            $table->string('requester_name');
            $table->dateTime('requested_at', 6);
            $table->enum('decision', ['approved', 'rejected'])->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->string('reviewer_name')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->unique(['opening_id', 'operation_id']);
            $table->index(['opening_id', 'decision', 'id'], 'treasury_correction_opening_decision');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('treasury_opening_corrections');
        Schema::dropIfExists('treasury_period_events');
    }
};
