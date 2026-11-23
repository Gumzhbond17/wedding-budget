<?php

use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\Payer;
use App\Models\Wedding;

it('lists the payers of a wedding by name with their payment counts', function () {
    $wedding = Wedding::factory()->create();
    $bride = Payer::factory()->for($wedding)->create(['name' => 'ເຈົ້າສາວ']);
    Payer::factory()->for($wedding)->create(['name' => 'ເຈົ້າບ່າວ']);
    Payer::factory()->create(); // another wedding
    ExpensePayment::factory()->for(Expense::factory()->for($wedding)->create())->count(2)->create(['payer_id' => $bride->id]);

    $this->actingAs($wedding->user)->getJson(route('v1.weddings.payers.index', $wedding))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'ເຈົ້າບ່າວ')
        ->assertJsonPath('data.0.payments_count', 0)
        ->assertJsonPath('data.1.name', 'ເຈົ້າສາວ')
        ->assertJsonPath('data.1.payments_count', 2);
});

it('creates and renames a payer, with names unique per wedding', function () {
    $wedding = Wedding::factory()->create();
    Payer::factory()->create(['name' => 'ເຈົ້າບ່າວ']); // same name in another wedding is fine

    $id = $this->actingAs($wedding->user)->postJson(route('v1.weddings.payers.store', $wedding), ['name' => '  ເຈົ້າບ່າວ  '])
        ->assertCreated()->assertJsonPath('data.name', 'ເຈົ້າບ່າວ')->json('data.id');

    $this->postJson(route('v1.weddings.payers.store', $wedding), ['name' => 'ເຈົ້າບ່າວ'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    // Renaming to its own name is not a duplicate.
    $this->putJson(route('v1.weddings.payers.update', [$wedding, $id]), ['name' => 'ເຈົ້າບ່າວ'])->assertOk();
    $this->putJson(route('v1.weddings.payers.update', [$wedding, $id]), ['name' => 'ຫຼ້າ'])
        ->assertOk()->assertJsonPath('data.name', 'ຫຼ້າ');
});

it('refuses to delete a payer still used by payments, even of a deleted expense', function () {
    $wedding = Wedding::factory()->create();
    $payer = Payer::factory()->for($wedding)->create();
    $expense = Expense::factory()->for($wedding)->create();
    ExpensePayment::factory()->for($expense)->create(['payer_id' => $payer->id]);
    $expense->delete();

    $this->actingAs($wedding->user)->deleteJson(route('v1.weddings.payers.destroy', [$wedding, $payer]))
        ->assertConflict()
        ->assertJsonPath('code', 'payer_in_use');

    expect($payer->fresh())->not->toBeNull();
});

it('deletes an unused payer', function () {
    $wedding = Wedding::factory()->create();
    $payer = Payer::factory()->for($wedding)->create();

    $this->actingAs($wedding->user)->deleteJson(route('v1.weddings.payers.destroy', [$wedding, $payer]))->assertNoContent();

    expect($payer->fresh())->toBeNull();
});
