<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_history', function (Blueprint $table): void {
            $table->foreignId('address_id')->nullable()->constrained('customer_addresses');
            $table->index(['customer_id', 'address_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_history', function (Blueprint $table): void {
            $table->dropForeign(['address_id']);
            $table->dropIndex(['customer_id', 'address_id', 'id']);
            $table->dropColumn('address_id');
        });
    }
};
