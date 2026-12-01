<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Envelopes can be saved with only the guest's name (decided 2026-11-24): the cards are
     * typed in a batch and the amount, group or date filled in later. An envelope without an
     * amount or a date is a draft and counts nowhere (docs/business-rules.md).
     *
     * gift_envelopes_amount_check (amount > 0) stays: a CHECK passes when its result is
     * UNKNOWN, so NULL is accepted while a typed 0 is still refused.
     */
    public function up(): void
    {
        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->decimal('amount', 20, 2)->nullable()->change();
            $table->string('guest_group', 20)->nullable()->change();
            $table->date('received_date')->nullable()->change();
        });
    }

    /**
     * Only reversible while no draft exists: inventing an amount, group or date would
     * create money that was never received, so the rollback stops instead.
     */
    public function down(): void
    {
        $drafts = DB::table('gift_envelopes')
            ->where(fn ($query) => $query->whereNull('amount')->orWhereNull('guest_group')->orWhereNull('received_date'))
            ->count();

        if ($drafts > 0) {
            throw new RuntimeException("{$drafts} gift envelope(s) have no amount, group or date; complete or delete them before rolling back.");
        }

        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->decimal('amount', 20, 2)->nullable(false)->change();
            $table->string('guest_group', 20)->nullable(false)->change();
            $table->date('received_date')->nullable(false)->change();
        });
    }
};
