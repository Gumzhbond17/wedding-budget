<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guest groups become a per-wedding list managed in Settings (decided 2026-11-24), replacing
 * the fixed App\Enums\GuestGroup. Every existing wedding gets the seven former groups as
 * editable rows, and each envelope is pointed at the row of its former group, so no envelope
 * changes group.
 *
 * The names are copied here instead of read from GuestGroup::DEFAULT_NAMES: a migration must
 * keep doing what it did when it ran, even after the defaults change.
 */
return new class extends Migration
{
    /** Former enum value => seeded name, in display order. */
    private const array GROUPS = [
        'groom_family' => "Groom's family",
        'bride_family' => "Bride's family",
        'relatives' => 'Relatives',
        'friends' => 'Friends',
        'colleagues' => 'Colleagues',
        'neighbors' => 'Neighbors',
        'other' => 'Other',
    ];

    public function up(): void
    {
        Schema::create('guest_groups', function (Blueprint $table) {
            $table->id();
            // Deleted explicitly by DeleteWedding (children before parents), like payers.
            $table->foreignId('wedding_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['wedding_id', 'name']);
        });

        $now = now();
        DB::table('weddings')->orderBy('id')->select('id')->chunk(500, function ($weddings) use ($now): void {
            $rows = [];
            foreach ($weddings as $wedding) {
                foreach (self::GROUPS as $name) {
                    $rows[] = ['wedding_id' => $wedding->id, 'name' => $name, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            DB::table('guest_groups')->insert($rows);
        });

        Schema::table('gift_envelopes', function (Blueprint $table) {
            // RESTRICT: a group still used by envelopes (trashed ones included) cannot be
            // deleted (409 guest_group_in_use). Same-wedding is checked by validation.
            $table->foreignId('guest_group_id')->nullable()->after('amount')->constrained()->restrictOnDelete();
        });

        foreach (self::GROUPS as $value => $name) {
            DB::table('gift_envelopes AS e')
                ->join('guest_groups AS g', fn ($join) => $join->on('g.wedding_id', '=', 'e.wedding_id')->where('g.name', $name))
                ->where('e.guest_group', $value)
                ->update(['e.guest_group_id' => DB::raw('g.id')]);
        }

        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->dropIndex(['wedding_id', 'guest_group']);
            $table->dropColumn('guest_group');
            // The summary and report GROUP BY the group within one wedding.
            $table->index(['wedding_id', 'guest_group_id']);
        });
    }

    /**
     * Groups keeping a seeded name go back to their enum value; renamed or custom groups have
     * no enum value, so their envelopes come back with no group.
     */
    public function down(): void
    {
        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->string('guest_group', 20)->nullable()->after('amount');
            $table->index(['wedding_id', 'guest_group']);
        });

        foreach (self::GROUPS as $value => $name) {
            DB::table('gift_envelopes AS e')
                ->join('guest_groups AS g', 'g.id', '=', 'e.guest_group_id')
                ->where('g.name', $name)
                ->update(['e.guest_group' => $value]);
        }

        Schema::table('gift_envelopes', function (Blueprint $table) {
            $table->dropIndex(['wedding_id', 'guest_group_id']);
            $table->dropConstrainedForeignId('guest_group_id');
        });

        Schema::dropIfExists('guest_groups');
    }
};
