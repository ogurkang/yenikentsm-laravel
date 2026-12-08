<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedBigInteger('supplier_id');
            $table->string('name');
            $table->string('brand', 100)->nullable();
            $table->string('category', 100)->nullable();
            $table->string('subcategory', 100)->nullable();
            $table->string('packaging', 80)->nullable();
            $table->decimal('volume_liters', 10, 3)->nullable();
            $table->unsignedInteger('units_per_pack')->default(1);
            $table->decimal('vat_rate', 5, 2);
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('store_visible')->default(false);
            $table->timestamps();
            $table->unique(['company_id', 'id']);
            $table->foreign(['company_id', 'supplier_id'])->references(['company_id', 'id'])->on('suppliers');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
