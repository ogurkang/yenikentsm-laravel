<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('company_memberships', function (Blueprint $table): void {
            $table->foreignId('company_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->boolean('active')->default(true);
            $table->primary(['company_id', 'user_id']);
        });

        Schema::create('permission_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->enum('role', ['admin', 'accounting', 'distributor', 'customer']);
            $table->string('name');
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'role', 'name']);
        });

        Schema::create('profile_permissions', function (Blueprint $table): void {
            $table->foreignId('profile_id')->constrained('permission_profiles');
            $table->string('permission', 100);
            $table->enum('effect', ['grant', 'deny']);
            $table->primary(['profile_id', 'permission']);
        });

        Schema::create('company_profile_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('profile_id');
            $table->primary(['company_id', 'user_id', 'profile_id']);
            $table->foreign(['company_id', 'user_id'], 'assignments_membership_fk')
                ->references(['company_id', 'user_id'])->on('company_memberships');
            $table->foreign(['company_id', 'profile_id'], 'assignments_profile_fk')
                ->references(['company_id', 'id'])->on('permission_profiles');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_profile_assignments');
        Schema::dropIfExists('profile_permissions');
        Schema::dropIfExists('permission_profiles');
        Schema::dropIfExists('company_memberships');
        Schema::dropIfExists('companies');
    }
};
