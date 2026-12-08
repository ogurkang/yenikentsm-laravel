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
        Schema::create('treasury_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('destination_id')->nullable();
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->enum('kind', ['opening', 'in', 'out', 'transfer']);
            $table->bigInteger('amount_cents');
            $table->date('movement_date');
            $table->string('note', 500);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->dateTime('recorded_at', 6);
            $table->unique(['company_id', 'operation_id']);
            $table->index(['company_id', 'account_id', 'kind']);
            $table->index(['company_id', 'destination_id']);
            $table->foreign(['company_id', 'account_id'], 'treasury_movement_account_fk')->references(['company_id', 'id'])->on('treasury_accounts');
            $table->foreign(['company_id', 'destination_id'], 'treasury_movement_destination_fk')->references(['company_id', 'id'])->on('treasury_accounts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('treasury_movements');
    }
};
