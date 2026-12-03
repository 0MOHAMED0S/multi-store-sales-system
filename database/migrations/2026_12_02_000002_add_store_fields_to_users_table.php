<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('store_id')
                ->nullable()
                ->after('id')
                ->constrained('stores')
                ->restrictOnDelete();
            $table->string('employee_code', 32)->nullable()->unique()->after('store_id');
            $table->string('role', 32)->default('cashier')->after('password');
            $table->boolean('is_active')->default(true)->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_id');
            $table->dropUnique(['employee_code']);
            $table->dropColumn(['employee_code', 'role', 'is_active']);
        });
    }
};
