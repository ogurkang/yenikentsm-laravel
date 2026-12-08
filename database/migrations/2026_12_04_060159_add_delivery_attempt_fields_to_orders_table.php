<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('delivery_failure_reason', 500)->nullable()->after('delivery_status');
            $table->foreignId('delivery_attempt_actor_id')->nullable()->after('delivery_failure_reason')->constrained('users');
            $table->string('delivery_attempt_actor_name')->nullable()->after('delivery_attempt_actor_id');
            $table->dateTime('delivery_attempted_at', 6)->nullable()->after('delivery_attempt_actor_name');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('delivery_attempt_actor_id');
            $table->dropColumn(['delivery_failure_reason', 'delivery_attempt_actor_name', 'delivery_attempted_at']);
        });
    }
};
