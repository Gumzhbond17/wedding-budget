<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Groom's or bride's side per envelope (App\Enums\WeddingSide), apart from the guest group
     * so "Friends" can be on either side. Nullable: existing envelopes start as "not
     * specified" rather than being guessed from their group name (decided 2026-11-30).
     */
    public function up(): void
    {
        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->string('side', 10)->nullable()->after('guest_group_id');
            // The summary, report and dashboard GROUP BY side within one wedding.
            $table->index(['wedding_id', 'side']);
        });
    }

    public function down(): void
    {
        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->dropIndex(['wedding_id', 'side']);
            $table->dropColumn('side');
        });
    }
};
