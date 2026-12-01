<?php

use App\Actions\Weddings\CreateWedding;
use App\Models\GiftEnvelope;
use App\Models\GuestGroup;
use App\Models\User;
use App\Models\Wedding;

it('gives a new wedding the default guest groups, listed in order with envelope counts', function () {
    $wedding = app(CreateWedding::class)->handle(User::factory()->create(), ['name' => 'Vanh & Noy']);
    GuestGroup::factory()->create(); // another wedding
    $friends = $wedding->guestGroups()->where('name', 'Friends')->sole();
    GiftEnvelope::factory()->for($wedding)->count(2)->create(['guest_group_id' => $friends->id]);
    // A trashed envelope still counts: it still blocks the delete.
    GiftEnvelope::factory()->for($wedding)->create(['guest_group_id' => $friends->id])->delete();

    $response = $this->actingAs($wedding->user)->getJson(route('v1.weddings.guest-groups.index', $wedding))
        ->assertOk()
        ->assertJsonCount(count(GuestGroup::DEFAULT_NAMES), 'data');

    expect($response->json('data.*.name'))->toBe(GuestGroup::DEFAULT_NAMES)
        ->and(collect($response->json('data'))->pluck('envelopes_count', 'name')->get('Friends'))->toBe(3);
});

it('creates and renames a guest group, with names unique per wedding', function () {
    $wedding = Wedding::factory()->create();
    GuestGroup::factory()->create(['name' => 'Classmates']); // same name in another wedding is fine

    $id = $this->actingAs($wedding->user)->postJson(route('v1.weddings.guest-groups.store', $wedding), ['name' => '  Classmates  '])
        ->assertCreated()->assertJsonPath('data.name', 'Classmates')->json('data.id');

    $this->postJson(route('v1.weddings.guest-groups.store', $wedding), ['name' => 'classmates'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson(route('v1.weddings.guest-groups.store', $wedding), ['name' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    // Renaming to its own name is not a duplicate.
    $this->putJson(route('v1.weddings.guest-groups.update', [$wedding, $id]), ['name' => 'Classmates'])->assertOk();
    $this->putJson(route('v1.weddings.guest-groups.update', [$wedding, $id]), ['name' => 'ໝູ່ໂຮງຮຽນ'])
        ->assertOk()->assertJsonPath('data.name', 'ໝູ່ໂຮງຮຽນ');
});

it('keeps envelopes on a renamed group', function () {
    $wedding = Wedding::factory()->create();
    $envelope = GiftEnvelope::factory()->for($wedding)->create();

    $this->actingAs($wedding->user)->putJson(route('v1.weddings.guest-groups.update', [$wedding, $envelope->guest_group_id]), ['name' => 'Uncle Bounmy side'])
        ->assertOk();

    $this->getJson(route('v1.weddings.gift-envelopes.show', [$wedding, $envelope]))
        ->assertJsonPath('data.guest_group.name', 'Uncle Bounmy side');
});

it('refuses to delete a group still used by envelopes, even deleted ones', function () {
    $wedding = Wedding::factory()->create();
    $envelope = GiftEnvelope::factory()->for($wedding)->create();
    $envelope->delete();
    $group = $envelope->guestGroup;

    $this->actingAs($wedding->user)->deleteJson(route('v1.weddings.guest-groups.destroy', [$wedding, $group]))
        ->assertConflict()
        ->assertJsonPath('code', 'guest_group_in_use');

    expect($group->fresh())->not->toBeNull();
});

it('deletes an unused group', function () {
    $wedding = Wedding::factory()->create();
    $group = GuestGroup::factory()->for($wedding)->create();

    $this->actingAs($wedding->user)->deleteJson(route('v1.weddings.guest-groups.destroy', [$wedding, $group]))->assertNoContent();

    expect($group->fresh())->toBeNull();
});
