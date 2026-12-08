<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->json('working_days')->nullable()->after('active');
            $table->time('working_start')->nullable()->after('working_days');
            $table->time('working_end')->nullable()->after('working_start');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropColumn(['working_days', 'working_start', 'working_end']);
        });
    }
};
