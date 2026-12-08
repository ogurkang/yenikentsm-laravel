<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('actor_name');
            $table->enum('operation', ['created', 'updated', 'deactivated', 'reactivated']);
            $table->json('changes');
            $table->dateTime('recorded_at');
            $table->index(['customer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_history');
    }
};
