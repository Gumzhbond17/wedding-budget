<?php

use App\Actions\Expenses\ManageExpensePayment;
use App\Enums\Currency;
use App\Enums\ExpenseStatus;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\Payer;
use App\Models\User;
use App\Models\Wedding;

/**
 * @return array{0: User, 1: Wedding, 2: Category}
 */
function expenseOwner(): array
{
    $user = User::factory()->create();
    $wedding = Wedding::factory()->for($user)->create();
    ExchangeRate::factory()->for($wedding)->create(['rate' => '21850.00000000', 'effective_date' => '2026-10-01']);

    return [$user, $wedding, Category::factory()->for($wedding)->create()];
}

beforeEach(fn () => $this->travelTo('2026-11-18'));

it('creates an expense with original and base amounts and an estimated outstanding', function () {
    [$user, $wedding, $category] = expenseOwner();

    $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $category->id, 'description' => 'Banquet hall', 'currency' => 'USD', 'estimated_amount' => '6500.00',
        'paid_amount' => '6500.00', 'base_estimated_amount' => '1.00',
    ])->assertCreated()
        ->assertJsonPath('data.estimated_amount', ['amount' => '6500.00', 'currency' => 'USD'])
        ->assertJsonPath('data.base_estimated_amount', ['amount' => '142025000.00', 'currency' => 'LAK'])
        ->assertJsonPath('data.paid_amount', ['amount' => '0.00', 'currency' => 'USD'])
        ->assertJsonPath('data.outstanding_amount', ['amount' => '6500.00', 'currency' => 'USD', 'basis' => 'estimated'])
        ->assertJsonPath('data.is_overpaid', false)
        ->assertJsonPath('data.status', 'planned');
});

it('labels outstanding as actual once the invoice is in, and flags overpayment', function () {
    [$user, $wedding] = expenseOwner();
    $expense = Expense::factory()->for($wedding)->invoiced('1000.00')->create();

    $this->actingAs($user)->postJson(route('v1.weddings.expenses.payments.store', [$wedding, $expense]), [
        'amount' => '1200.00', 'paid_date' => '2026-11-10',
    ])->assertCreated();

    $this->getJson(route('v1.weddings.expenses.show', [$wedding, $expense]))
        ->assertOk()
        ->assertJsonPath('data.outstanding_amount', ['amount' => '0.00', 'currency' => 'LAK', 'basis' => 'actual'])
        ->assertJsonPath('data.is_overpaid', true)
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonCount(1, 'data.payments');
});

it('records a quick-entry expense as paid with one payment on the paid date', function () {
    [$user, $wedding, $category] = expenseOwner();

    $response = $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $category->id, 'description' => 'Hall deposit', 'currency' => 'USD',
        'estimated_amount' => '500.00', 'actual_amount' => '500.00', 'paid_date' => '2026-11-15',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid_amount', ['amount' => '500.00', 'currency' => 'USD'])
        ->assertJsonPath('data.base_paid_amount', ['amount' => '10925000.00', 'currency' => 'LAK'])
        ->assertJsonPath('data.outstanding_amount.amount', '0.00')
        // The payment comes back with the expense, so the SPA can attach its receipt next.
        ->assertJsonPath('data.payments.0.paid_date', '2026-11-15')
        ->assertJsonPath('data.payments.0.receipt', null);

    $this->getJson(route('v1.weddings.expenses.show', [$wedding, $response->json('data.id')]))
        ->assertJsonCount(1, 'data.payments')
        ->assertJsonPath('data.payments.0.paid_date', '2026-11-15');
});

it('rejects a quick-entry expense without a positive actual amount or with a future paid date', function (array $input, string $field) {
    [$user, $wedding, $category] = expenseOwner();

    $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $category->id, 'description' => 'Hall', 'estimated_amount' => '100.00', ...$input,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(Expense::count())->toBe(0);
})->with([
    'no actual' => [['paid_date' => '2026-11-15'], 'actual_amount'],
    'zero actual' => [['actual_amount' => '0.00', 'paid_date' => '2026-11-15'], 'actual_amount'],
    'future date' => [['actual_amount' => '100.00', 'paid_date' => '2026-11-19'], 'paid_date'],
]);

it('keeps the single quick-entry payment in step when the expense is edited', function () {
    [$user, $wedding, $category] = expenseOwner();
    $id = $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $category->id, 'description' => 'Flowers', 'estimated_amount' => '1000000.00',
        'actual_amount' => '1000000.00', 'paid_date' => '2026-11-10',
    ])->json('data.id');

    $this->patchJson(route('v1.weddings.expenses.update', [$wedding, $id]), [
        'estimated_amount' => '1200000.00', 'actual_amount' => '1200000.00', 'paid_date' => '2026-11-12',
    ])->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid_amount.amount', '1200000.00');

    $this->getJson(route('v1.weddings.expenses.show', [$wedding, $id]))
        ->assertJsonCount(1, 'data.payments')
        ->assertJsonPath('data.payments.0.paid_date', '2026-11-12')
        ->assertJsonPath('data.payments.0.amount.amount', '1200000.00');
});

it('records the payer on the quick-entry payment and keeps it in step on edit', function () {
    [$user, $wedding, $category] = expenseOwner();
    [$groom, $mother] = Payer::factory()->for($wedding)->count(2)->sequence(['name' => 'ເຈົ້າບ່າວ'], ['name' => 'ແມ່ເຈົ້າສາວ'])->create();

    $id = $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $category->id, 'description' => 'Rings', 'estimated_amount' => '500000.00',
        'actual_amount' => '500000.00', 'paid_date' => '2026-11-10', 'payer_id' => $groom->id,
    ])->assertCreated()
        ->assertJsonPath('data.payments.0.payer', ['id' => $groom->id, 'name' => 'ເຈົ້າບ່າວ'])
        ->json('data.id');

    $this->patchJson(route('v1.weddings.expenses.update', [$wedding, $id]), [
        'actual_amount' => '500000.00', 'paid_date' => '2026-11-10', 'payer_id' => $mother->id,
    ])->assertOk()->assertJsonPath('data.payments.0.payer.id', $mother->id);

    // Without paid_date nothing is synced, so payer_id alone is ignored.
    $this->patchJson(route('v1.weddings.expenses.update', [$wedding, $id]), ['payer_id' => $groom->id])
        ->assertOk()->assertJsonPath('data.payments.0.payer.id', $mother->id);
});

it('refuses a payer of another wedding, with the same message as a missing one', function (string $route) {
    [$user, $wedding, $category] = expenseOwner();
    $foreign = Payer::factory()->create();
    $expense = Expense::factory()->for($wedding)->invoiced('100.00')->create();

    $request = match ($route) {
        'expense' => fn (int $payerId) => $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
            'category_id' => $category->id, 'description' => 'Hall', 'estimated_amount' => '100.00',
            'actual_amount' => '100.00', 'paid_date' => '2026-11-10', 'payer_id' => $payerId,
        ]),
        'payment' => fn (int $payerId) => $this->actingAs($user)->postJson(route('v1.weddings.expenses.payments.store', [$wedding, $expense]), [
            'amount' => '100.00', 'paid_date' => '2026-11-10', 'payer_id' => $payerId,
        ]),
    };

    $foreignMessage = $request($foreign->id)->assertUnprocessable()->json('errors.payer_id.0');
    $missingMessage = $request(999_999)->assertUnprocessable()->json('errors.payer_id.0');

    expect($foreignMessage)->toBe($missingMessage)
        ->and(ExpensePayment::query()->where('payer_id', $foreign->id)->exists())->toBeFalse();
})->with(['expense', 'payment']);

it('filters expenses by payer', function () {
    [$user, $wedding] = expenseOwner();
    [$mother, $bride] = Payer::factory()->for($wedding)->count(2)->create();
    $payments = app(ManageExpensePayment::class);
    $byMother = Expense::factory()->for($wedding)->invoiced('100.00')->create();
    $payments->create($byMother, ['amount' => '100.00', 'paid_date' => '2026-11-01', 'payer_id' => $mother->id]);
    $byBride = Expense::factory()->for($wedding)->invoiced('100.00')->create();
    $payments->create($byBride, ['amount' => '100.00', 'paid_date' => '2026-11-01', 'payer_id' => $bride->id]);

    $this->actingAs($user)->getJson(route('v1.weddings.expenses.index', ['wedding' => $wedding, 'payer_id' => $mother->id]))
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $byMother->id)
        ->assertJsonPath('data.0.payments.0.payer.name', $mother->name);
});

it('refuses a paid date edit on an expense with several payments', function () {
    [$user, $wedding] = expenseOwner();
    $expense = Expense::factory()->for($wedding)->invoiced('1000.00')->create();

    foreach (['2026-11-01', '2026-11-02'] as $date) {
        $this->actingAs($user)->postJson(route('v1.weddings.expenses.payments.store', [$wedding, $expense]), [
            'amount' => '400.00', 'paid_date' => $date,
        ])->assertCreated();
    }

    $this->patchJson(route('v1.weddings.expenses.update', [$wedding, $expense]), ['paid_date' => '2026-11-05'])
        ->assertUnprocessable()->assertJsonValidationErrors('paid_date');

    expect($expense->refresh()->paid_amount)->toBe('800.00');
});

it('rejects statuses derived from payments', function (string $status) {
    [$user, $wedding, $category] = expenseOwner();

    $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $category->id, 'description' => 'Hall', 'estimated_amount' => '100.00', 'status' => $status,
    ])->assertUnprocessable()->assertJsonValidationErrors('status');
})->with(['partially_paid', 'paid']);

it('rejects a revenue category for an expense', function () {
    [$user, $wedding] = expenseOwner();
    $revenueCategory = Category::factory()->revenue()->for($wedding)->create();

    $this->actingAs($user)->postJson(route('v1.weddings.expenses.store', $wedding), [
        'category_id' => $revenueCategory->id, 'description' => 'Hall', 'estimated_amount' => '100.00',
    ])->assertUnprocessable()->assertJsonValidationErrors('category_id');
});

it('filters expenses by paid date and returns their last paid date', function () {
    [$user, $wedding] = expenseOwner();
    $payments = app(ManageExpensePayment::class);
    $inRange = Expense::factory()->for($wedding)->invoiced('1000.00')->create();
    $payments->create($inRange, ['amount' => '400.00', 'paid_date' => '2026-10-20']);
    $payments->create($inRange, ['amount' => '600.00', 'paid_date' => '2026-11-05']);
    $outOfRange = Expense::factory()->for($wedding)->invoiced('1000.00')->create();
    $payments->create($outOfRange, ['amount' => '1000.00', 'paid_date' => '2026-11-16']);
    Expense::factory()->for($wedding)->create();

    $this->actingAs($user)->getJson(route('v1.weddings.expenses.index', [
        'wedding' => $wedding, 'date_from' => '2026-10-01', 'date_to' => '2026-10-31',
    ]))->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $inRange->id)
        ->assertJsonPath('data.0.last_paid_date', '2026-11-05')
        // Payments come with the list, in date order, so it can show and attach receipts.
        ->assertJsonPath('data.0.payments.0.paid_date', '2026-10-20')
        ->assertJsonPath('data.0.payments.1.paid_date', '2026-11-05')
        ->assertJsonPath('data.0.payments.1.receipt', null);

    $this->getJson(route('v1.weddings.expenses.index', ['wedding' => $wedding, 'sort' => '-last_paid_date']))
        ->assertOk()
        ->assertJsonPath('data.0.id', $outOfRange->id)
        ->assertJsonPath('data.2.last_paid_date', null);
});

it('soft deletes an expense', function () {
    [$user, $wedding] = expenseOwner();
    $expense = Expense::factory()->for($wedding)->create();

    $this->actingAs($user)->deleteJson(route('v1.weddings.expenses.destroy', [$wedding, $expense]))->assertNoContent();

    expect($expense->refresh()->trashed())->toBeTrue();
});

it('updates an expense at its snapshotted rate, ignoring client-sent rates and base amounts', function () {
    [$user, $wedding] = expenseOwner();
    // A newer rate must not leak into an existing record whose currency did not change.
    ExchangeRate::factory()->for($wedding)->create(['rate' => '23000.00000000', 'effective_date' => '2026-11-01']);
    $expense = Expense::factory()->for($wedding)->inCurrency(Currency::USD, '21850.00000000', '6500.00')->create();

    $this->actingAs($user)->patchJson(route('v1.weddings.expenses.update', [$wedding, $expense]), [
        'actual_amount' => '6800.00', 'exchange_rate' => '1', 'base_actual_amount' => '1.00',
    ])->assertOk()
        ->assertJsonPath('data.actual_amount', ['amount' => '6800.00', 'currency' => 'USD'])
        ->assertJsonPath('data.exchange_rate', '21850.00000000')
        ->assertJsonPath('data.base_actual_amount', ['amount' => '148580000.00', 'currency' => 'LAK']);

    expect($expense->refresh())
        ->exchange_rate->toBe('21850.00000000')
        ->base_actual_amount->toBe('148580000.00');
});

it('rejects a status derived from payments on update with 422', function () {
    [$user, $wedding] = expenseOwner();
    $expense = Expense::factory()->for($wedding)->create();

    $this->actingAs($user)->patchJson(route('v1.weddings.expenses.update', [$wedding, $expense]), ['status' => 'paid'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($expense->refresh()->status)->toBe(ExpenseStatus::Planned);
});
