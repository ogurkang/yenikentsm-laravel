<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_price_priorities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->json('priority');
            $table->dateTime('effective_at', 6);
            $table->index(['company_id', 'effective_at', 'id'], 'company_price_priority_effective_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_price_priorities');
    }
};
