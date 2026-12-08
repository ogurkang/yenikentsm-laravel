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
        Schema::create('expense_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('path')->unique();
            $table->string('name', 150);
            $table->string('mime', 40);
        });
        foreach (['expenses', 'expense_payments'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('document_id')->nullable()->unique()->constrained('expense_documents');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['expense_payments', 'expenses'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropForeign(['document_id']);
            });
            Schema::table($name, function (Blueprint $table): void {
                $table->dropUnique(['document_id']);
            });
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('document_id');
            });
        }
        Schema::dropIfExists('expense_documents');
    }
};
