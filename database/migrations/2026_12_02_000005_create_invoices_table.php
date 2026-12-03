<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->string('invoice_number', 64);
            $table->string('status', 32)->default('paid');
            $table->string('currency', 3)->default('EGP');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('total', 12, 2);
            $table->unsignedInteger('items_count');
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->unique(['store_id', 'invoice_number']);
            $table->index(['store_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
