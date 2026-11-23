<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who paid: a payer list managed per wedding in Settings, referenced by payments by id, so the
 * report groups by payer without spellings splitting one person into several rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payers', function (Blueprint $table) {
            $table->id();
            // Deleted explicitly by DeleteWedding (children before parents), like categories.
            $table->foreignId('wedding_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['wedding_id', 'name']);
        });

        Schema::table('expense_payments', function (Blueprint $table) {
            // RESTRICT: a payer still used by payments cannot be deleted (409 payer_in_use).
            // Same-wedding is checked by ManageExpensePayment (payments carry no wedding_id).
            $table->foreignId('payer_id')->nullable()->after('payment_method')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expense_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payer_id');
        });

        Schema::dropIfExists('payers');
    }
};
