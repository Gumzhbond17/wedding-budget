<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A payment can now hold several receipt files (decided 2026-12-01: up to 5, e.g. one photo per
 * page of an invoice). The single receipt_* columns on expense_payments move into one row per
 * file here, so there is one source of truth and existing files keep working unchanged: their
 * paths on the private disk are copied as they are.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('expense_payment_receipts', function (Blueprint $table) {
            $table->id();
            // Cascade: a payment's receipt rows go with it. The files on disk are removed by the
            // code that deletes the payment (after its transaction commits), never by the DB.
            $table->foreignId('expense_payment_id')->constrained()->cascadeOnDelete();

            // Random name chosen by the server under payments/{payment}/; never the client's name.
            $table->string('path');
            $table->string('original_name'); // display only
            $table->string('mime_type', 100); // sniffed from the content at upload
            $table->unsignedInteger('size'); // bytes

            $table->timestamps();
        });

        DB::statement('INSERT INTO expense_payment_receipts
                (expense_payment_id, path, original_name, mime_type, size, created_at, updated_at)
            SELECT id, receipt_path, COALESCE(receipt_original_name, \'receipt\'),
                COALESCE(receipt_mime_type, \'application/octet-stream\'), COALESCE(receipt_size, 0),
                updated_at, updated_at
            FROM expense_payments
            WHERE receipt_path IS NOT NULL');

        Schema::table('expense_payments', function (Blueprint $table) {
            $table->dropColumn(['receipt_path', 'receipt_original_name', 'receipt_mime_type', 'receipt_size']);
        });
    }

    /**
     * Reverse the migrations. Only the first receipt of each payment fits the old columns; the
     * rows of any further files are dropped (their files stay on disk, unreferenced).
     */
    public function down(): void
    {
        Schema::table('expense_payments', function (Blueprint $table) {
            $table->string('receipt_path')->nullable()->after('notes');
            $table->string('receipt_original_name')->nullable()->after('receipt_path');
            $table->string('receipt_mime_type', 100)->nullable()->after('receipt_original_name');
            $table->unsignedInteger('receipt_size')->nullable()->after('receipt_mime_type');
        });

        DB::statement('UPDATE expense_payments p
            JOIN expense_payment_receipts r ON r.id = (
                SELECT MIN(id) FROM expense_payment_receipts WHERE expense_payment_id = p.id
            )
            SET p.receipt_path = r.path,
                p.receipt_original_name = r.original_name,
                p.receipt_mime_type = r.mime_type,
                p.receipt_size = r.size');

        Schema::dropIfExists('expense_payment_receipts');
    }
};
