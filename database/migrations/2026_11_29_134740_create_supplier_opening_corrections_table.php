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
        Schema::create('supplier_opening_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('opening_id')->constrained('supplier_opening_balances');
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
            $table->index(['opening_id', 'decision', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_opening_corrections');
    }
};
