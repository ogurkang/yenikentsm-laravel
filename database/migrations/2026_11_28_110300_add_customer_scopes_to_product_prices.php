<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->unique(['company_id', 'id'], 'customers_company_record_unique');
            $table->index(['company_id', 'group_name']);
        });

        Schema::table('product_prices', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('group_name', 100)->nullable();
            $table->foreign(['company_id', 'customer_id'], 'prices_customer_fk')->references(['company_id', 'id'])->on('customers');
            $table->index(['company_id', 'product_id', 'price_type', 'customer_id', 'group_name', 'effective_at'], 'prices_scope_index');
        });
    }

    public function down(): void
    {
        Schema::table('product_prices', function (Blueprint $table): void {
            $table->dropForeign('prices_customer_fk');
            $table->dropIndex('prices_scope_index');
            $table->dropColumn(['customer_id', 'group_name']);
        });
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropUnique('customers_company_record_unique');
            $table->dropIndex(['company_id', 'group_name']);
        });
    }
};
