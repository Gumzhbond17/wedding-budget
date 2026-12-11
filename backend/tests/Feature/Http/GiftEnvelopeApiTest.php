<?php

use App\Enums\Currency;
use App\Enums\WeddingSide;
use App\Models\GiftEnvelope;
use App\Models\GuestGroup;
use App\Models\User;
use App\Models\Wedding;

/**
 * A wedding with the default guest groups, as CreateWedding makes it.
 *
 * @return array{0: User, 1: Wedding}
 */
function envelopeOwner(Currency $base = Currency::LAK): array
{
    $user = User::factory()->create();
    $wedding = Wedding::factory()->for($user)->create(['base_currency' => $base]);
    $wedding->createDefaultGuestGroups();

    return [$user, $wedding];
}

function guestGroupId(Wedding $wedding, string $name): int
{
    return $wedding->guestGroups()->where('name', $name)->value('id');
}

it('records an envelope in the wedding base currency, ignoring a client-sent currency', function () {
    [$user, $wedding] = envelopeOwner(Currency::USD);
    $groomFamily = guestGroupId($wedding, "Groom's family");

    $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), [
        'full_name' => 'ທ້າວ ບຸນມີ ແສງດາລາ', 'amount' => '50.00', 'guest_group_id' => $groomFamily,
        'received_date' => '2027-02-20', 'notes' => 'Table 4', 'currency' => 'THB',
    ])->assertCreated()
        ->assertJsonPath('data.full_name', 'ທ້າວ ບຸນມີ ແສງດາລາ')
        ->assertJsonPath('data.amount', ['amount' => '50.00', 'currency' => 'USD'])
        ->assertJsonPath('data.guest_group_id', $groomFamily)
        ->assertJsonPath('data.guest_group', ['id' => $groomFamily, 'name' => "Groom's family"])
        ->assertJsonPath('data.received_date', '2027-02-20')
        ->assertJsonPath('data.notes', 'Table 4');

    expect($wedding->giftEnvelopes()->sole()->amount)->toBe('50.00');
});

it('stores large LAK amounts exactly', function () {
    [$user, $wedding] = envelopeOwner();

    $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), [
        'full_name' => 'Sponsor', 'amount' => '999999999999999999.99', 'received_date' => '2027-02-20',
    ])->assertCreated()->assertJsonPath('data.amount.amount', '999999999999999999.99');
});

it('validates the envelope', function (Closure $input, array $errors) {
    [$user, $wedding] = envelopeOwner();

    $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), [
        'full_name' => 'Noy', 'amount' => '100000.00', 'received_date' => '2027-02-20', ...$input($wedding),
    ])->assertUnprocessable()->assertJsonValidationErrors($errors);

    expect($wedding->giftEnvelopes()->exists())->toBeFalse();
})->with([
    'missing name' => [fn () => ['full_name' => ''], ['full_name']],
    'name too long' => [fn () => ['full_name' => str_repeat('a', 151)], ['full_name']],
    'zero amount' => [fn () => ['amount' => '0.00'], ['amount']],
    'float-style amount' => [fn () => ['amount' => '1e6'], ['amount']],
    'unknown group' => [fn () => ['guest_group_id' => 999999], ['guest_group_id']],
    // IDOR: a group id of another wedding is refused like an unknown one.
    'group of another wedding' => [fn () => ['guest_group_id' => GuestGroup::factory()->create()->id], ['guest_group_id']],
    'bad date' => [fn () => ['received_date' => '20/02/2027'], ['received_date']],
    'unknown side' => [fn () => ['side' => 'both'], ['side']],
]);

it('records the side of an envelope, filters by it and totals per side', function () {
    [$user, $wedding] = envelopeOwner();
    $friends = guestGroupId($wedding, 'Friends');

    $groomFriend = $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), [
        'full_name' => 'Bounmy', 'amount' => '500000.00', 'guest_group_id' => $friends, 'side' => 'groom', 'received_date' => '2027-02-20',
    ])->assertCreated()->assertJsonPath('data.side', 'groom')->json('data.id');
    GiftEnvelope::factory()->for($wedding)->create(['guest_group_id' => $friends, 'side' => WeddingSide::Bride, 'amount' => '300000.00']);
    GiftEnvelope::factory()->for($wedding)->create(['side' => null, 'amount' => '200000.00']);
    // A draft counts in the side's count, not its total.
    GiftEnvelope::factory()->for($wedding)->draft()->create(['side' => WeddingSide::Bride]);

    $this->getJson(route('v1.weddings.gift-envelopes.index', $wedding))
        ->assertJsonPath('meta.summary.sides', [
            'groom' => ['count' => 1, 'total' => ['amount' => '500000.00', 'currency' => 'LAK']],
            'bride' => ['count' => 2, 'total' => ['amount' => '300000.00', 'currency' => 'LAK']],
            'none' => ['count' => 1, 'total' => ['amount' => '200000.00', 'currency' => 'LAK']],
        ])
        // Both Friends envelopes stay one group line, whatever their side.
        ->assertJsonPath('meta.summary.groups.3.count', 2);
    $this->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'side' => 'bride']))
        ->assertJsonPath('meta.total', 2);
    $this->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'side' => 'none']))
        ->assertJsonPath('meta.total', 1);
    $this->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'side' => 'both']))
        ->assertUnprocessable()->assertJsonValidationErrors('side');

    $this->getJson(route('v1.weddings.dashboard', $wedding))
        ->assertJsonPath('data.summary.revenue.gift_envelopes.amount', '1000000.00')
        ->assertJsonPath('data.summary.gift_envelopes_by_side', [
            'groom' => ['amount' => '500000.00', 'currency' => 'LAK'],
            'bride' => ['amount' => '300000.00', 'currency' => 'LAK'],
            'none' => ['amount' => '200000.00', 'currency' => 'LAK'],
        ]);

    // Clearing the side again moves the envelope to "not specified".
    $this->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $groomFriend]), ['side' => null])
        ->assertOk()->assertJsonPath('data.side', null);
    $this->getJson(route('v1.weddings.gift-envelopes.index', $wedding))
        ->assertJsonPath('meta.summary.sides.groom.count', 0)
        ->assertJsonPath('meta.summary.sides.none.total.amount', '700000.00');
});

it('refuses a second envelope with the same full name in a wedding', function (string $typed) {
    [$user, $wedding] = envelopeOwner();
    GiftEnvelope::factory()->for($wedding)->create(['full_name' => 'ທ່ານ ກິດສະໜາ ໄຊບຸນນໍາ']);

    $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), ['full_name' => $typed])
        ->assertUnprocessable()->assertJsonValidationErrors('full_name');

    expect($wedding->giftEnvelopes()->count())->toBe(1);
})->with([
    'same name' => 'ທ່ານ ກິດສະໜາ ໄຊບຸນນໍາ',
    'extra spaces' => '  ທ່ານ  ກິດສະໜາ   ໄຊບຸນນໍາ ',
]);

it('allows the same full name in another wedding or after the first was deleted', function () {
    [$user, $wedding] = envelopeOwner();
    GiftEnvelope::factory()->create(['full_name' => 'Noy Keo']); // another wedding
    GiftEnvelope::factory()->for($wedding)->create(['full_name' => 'Noy Keo'])->delete();

    $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), ['full_name' => ' Noy  Keo '])
        ->assertCreated()->assertJsonPath('data.full_name', 'Noy Keo');
});

it('refuses renaming an envelope to the name of another, but keeps its own name', function () {
    [$user, $wedding] = envelopeOwner();
    GiftEnvelope::factory()->for($wedding)->create(['full_name' => 'Noy Keo']);
    $envelope = GiftEnvelope::factory()->for($wedding)->create(['full_name' => 'Bounmy']);

    $this->actingAs($user)->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $envelope]), ['full_name' => 'Noy Keo'])
        ->assertUnprocessable()->assertJsonValidationErrors('full_name');
    $this->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $envelope]), ['full_name' => 'Bounmy', 'notes' => 'Table 2'])
        ->assertOk();
});

it('refuses a group of another wedding on update', function () {
    [$user, $wedding] = envelopeOwner();
    $envelope = GiftEnvelope::factory()->for($wedding)->create();

    $this->actingAs($user)->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $envelope]), [
        'guest_group_id' => GuestGroup::factory()->create()->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('guest_group_id');
});

it('saves a draft with only the name, counted nowhere until completed', function () {
    [$user, $wedding] = envelopeOwner();
    GiftEnvelope::factory()->for($wedding)->create(['amount' => '300000.00', 'guest_group_id' => guestGroupId($wedding, 'Friends'), 'received_date' => '2027-02-20']);

    $id = $this->actingAs($user)->postJson(route('v1.weddings.gift-envelopes.store', $wedding), [
        'full_name' => 'Noy', 'amount' => null, 'guest_group_id' => null, 'received_date' => null,
    ])->assertCreated()
        ->assertJsonPath('data.amount', null)
        ->assertJsonPath('data.guest_group_id', null)
        ->assertJsonPath('data.guest_group', null)
        ->assertJsonPath('data.received_date', null)
        ->assertJsonPath('data.is_draft', true)
        ->json('data.id');

    // An amount without a date is still a draft: it has no month in the cash flow.
    GiftEnvelope::factory()->for($wedding)->create(['amount' => '900000.00', 'received_date' => null]);

    $this->getJson(route('v1.weddings.gift-envelopes.index', $wedding))
        ->assertJsonPath('meta.summary.count', 3)
        ->assertJsonPath('meta.summary.drafts', 2)
        ->assertJsonPath('meta.summary.total.amount', '300000.00')
        ->assertJsonPath('meta.summary.ungrouped.count', 1);
    $this->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'draft' => 1]))
        ->assertJsonPath('meta.total', 2);
    $this->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'draft' => 0]))
        ->assertJsonPath('meta.total', 1);
    $this->getJson(route('v1.weddings.dashboard', $wedding))
        ->assertJsonPath('data.summary.revenue.received.amount', '300000.00')
        ->assertJsonCount(1, 'data.cash_flow')
        ->assertJsonPath('data.cash_flow.0.inflow.amount', '300000.00');

    // Completing the amount and date (the group may stay empty) makes it count.
    $this->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $id]), [
        'amount' => '200000.00', 'received_date' => '2027-02-20',
    ])->assertOk()->assertJsonPath('data.is_draft', false);

    $this->getJson(route('v1.weddings.gift-envelopes.index', $wedding))
        ->assertJsonPath('meta.summary.total.amount', '500000.00')
        ->assertJsonPath('meta.summary.ungrouped.total.amount', '200000.00');
    $this->getJson(route('v1.weddings.report', $wedding))
        ->assertJsonPath('data.totals.gift_envelopes.amount', '500000.00')
        ->assertJsonPath('data.gift_envelopes_by_group.1.id', null)
        ->assertJsonPath('data.gift_envelopes_by_group.1.name', null);
});

it('empties the amount of an envelope again, making it a draft', function () {
    [$user, $wedding] = envelopeOwner();
    $envelope = GiftEnvelope::factory()->for($wedding)->create(['amount' => '100000.00']);

    $this->actingAs($user)->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $envelope]), ['amount' => null])
        ->assertOk()
        ->assertJsonPath('data.amount', null)
        ->assertJsonPath('data.is_draft', true);
});

it('searches, filters, sorts and paginates envelopes, with totals per group following the other filters', function () {
    [$user, $wedding] = envelopeOwner();
    $friends = guestGroupId($wedding, 'Friends');
    $colleagues = guestGroupId($wedding, 'Colleagues');
    $envelope = fn (string $name, string $amount, int $group, string $date) => GiftEnvelope::factory()->for($wedding)
        ->create(['full_name' => $name, 'amount' => $amount, 'guest_group_id' => $group, 'received_date' => $date]);
    $envelope('Bounmy Sengdara', '300000.00', $friends, '2027-02-20');
    $envelope('Mr Bounmy Keo', '500000.00', $friends, '2027-02-20');
    $envelope('Bounmy Phan', '900000.00', $colleagues, '2027-02-20');
    $envelope('Noy Inthavong', '200000.00', $friends, '2027-01-10');
    $envelope('Bounmy Trashed', '700000.00', $friends, '2027-02-20')->delete();
    GiftEnvelope::factory()->create(['full_name' => 'Bounmy Elsewhere']); // another wedding

    $response = $this->actingAs($user)->getJson(route('v1.weddings.gift-envelopes.index', [
        'wedding' => $wedding, 'search' => 'bounmy', 'guest_group_id' => $friends,
        'date_from' => '2027-02-01', 'date_to' => '2027-02-28', 'sort' => '-amount', 'per_page' => 1,
    ]))->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.full_name', 'Mr Bounmy Keo')
        ->assertJsonPath('data.0.guest_group.name', 'Friends')
        ->assertJsonPath('meta.summary.count', 4)
        ->assertJsonPath('meta.summary.total', ['amount' => '1900000.00', 'currency' => 'LAK'])
        ->assertJsonPath('meta.summary.filtered', ['count' => 2, 'total' => ['amount' => '800000.00', 'currency' => 'LAK']]);

    // Every group of the wedding, in Settings order, with zeros when unused. Search and dates
    // apply; the group filter itself does not, so the other groups can still be chosen.
    expect(collect($response->json('meta.summary.groups'))->pluck('total.amount', 'name')->all())->toBe([
        "Groom's family" => '0.00', "Bride's family" => '0.00', 'Relatives' => '0.00',
        'Friends' => '800000.00', 'Colleagues' => '900000.00', 'Neighbors' => '0.00', 'Other' => '0.00',
    ]);
});

it('counts each group, side and draft line as the number of rows choosing it lists', function () {
    [$user, $wedding] = envelopeOwner();
    $friends = guestGroupId($wedding, 'Friends');
    $envelope = fn (?int $group, ?string $side, ?string $amount) => GiftEnvelope::factory()->for($wedding)
        ->create(['guest_group_id' => $group, 'side' => $side, 'amount' => $amount, 'received_date' => '2027-02-20']);
    $envelope($friends, 'groom', '100000.00');
    $envelope($friends, 'bride', '200000.00');
    $envelope($friends, 'bride', null); // draft
    $envelope(null, 'bride', '400000.00');
    $envelope(null, null, '800000.00');

    $list = fn (array $query) => $this->actingAs($user)
        ->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, ...$query]))->assertOk();

    // Groups follow the side filter; sides keep every figure so the user can switch.
    $list(['side' => 'bride'])
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.summary.count', 5)
        ->assertJsonPath('meta.summary.filtered.count', 3)
        ->assertJsonPath('meta.summary.filtered.total.amount', '600000.00')
        ->assertJsonPath('meta.summary.groups.3.count', 2)
        ->assertJsonPath('meta.summary.groups.3.total.amount', '200000.00')
        ->assertJsonPath('meta.summary.ungrouped.count', 1)
        ->assertJsonPath('meta.summary.sides.groom.count', 1)
        ->assertJsonPath('meta.summary.drafts', 1);

    $list(['side' => 'bride', 'guest_group_id' => $friends])
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.summary.filtered.count', 2)
        ->assertJsonPath('meta.summary.sides.groom.count', 1)
        ->assertJsonPath('meta.summary.ungrouped.count', 1);

    // none: envelopes with no group yet.
    $list(['guest_group_id' => 'none'])
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.summary.filtered.total.amount', '1200000.00')
        ->assertJsonPath('meta.summary.sides.bride.count', 1)
        ->assertJsonPath('meta.summary.sides.none.count', 1)
        ->assertJsonPath('meta.summary.drafts', 0);

    $list(['draft' => 1])
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.summary.filtered.count', 1)
        ->assertJsonPath('meta.summary.sides.bride.count', 1)
        ->assertJsonPath('meta.summary.sides.groom.count', 0);

    $this->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'guest_group_id' => 'all']))
        ->assertUnprocessable()->assertJsonValidationErrors('guest_group_id');
});

it('matches LIKE wildcards in the search literally', function () {
    [$user, $wedding] = envelopeOwner();
    GiftEnvelope::factory()->for($wedding)->create(['full_name' => 'Noy']);
    GiftEnvelope::factory()->for($wedding)->create(['full_name' => '100% Noy']);

    $this->actingAs($user)->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'search' => '%']))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.full_name', '100% Noy');
});

it('rejects unknown sort keys', function () {
    [$user, $wedding] = envelopeOwner();

    $this->actingAs($user)->getJson(route('v1.weddings.gift-envelopes.index', ['wedding' => $wedding, 'sort' => 'wedding_id']))
        ->assertUnprocessable()->assertJsonValidationErrors('sort');
});

it('updates and soft deletes an envelope', function () {
    [$user, $wedding] = envelopeOwner();
    $envelope = GiftEnvelope::factory()->for($wedding)->create(['amount' => '100000.00']);
    $neighbors = guestGroupId($wedding, 'Neighbors');

    $this->actingAs($user)->patchJson(route('v1.weddings.gift-envelopes.update', [$wedding, $envelope]), [
        'amount' => '150000.00', 'guest_group_id' => $neighbors,
    ])->assertOk()
        ->assertJsonPath('data.amount.amount', '150000.00')
        ->assertJsonPath('data.guest_group', ['id' => $neighbors, 'name' => 'Neighbors']);

    $this->deleteJson(route('v1.weddings.gift-envelopes.destroy', [$wedding, $envelope]))->assertNoContent();

    expect($envelope->refresh()->trashed())->toBeTrue();
});

it('shows the envelope total on the dashboard', function () {
    [$user, $wedding] = envelopeOwner();
    GiftEnvelope::factory()->for($wedding)->create(['amount' => '400000.00']);

    $this->actingAs($user)->getJson(route('v1.weddings.dashboard', $wedding))
        ->assertOk()
        ->assertJsonPath('data.summary.revenue.gift_envelopes', ['amount' => '400000.00', 'currency' => 'LAK'])
        ->assertJsonPath('data.summary.revenue.received', ['amount' => '400000.00', 'currency' => 'LAK']);
});
