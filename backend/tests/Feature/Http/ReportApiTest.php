<?php

use App\Enums\Currency;
use App\Enums\WeddingSide;
use App\Models\Category;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GiftEnvelope;
use App\Models\GuestGroup;
use App\Models\Payer;
use App\Models\Revenue;
use App\Models\Wedding;
use App\Services\FinancialReportService;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->travelTo('2026-12-05'));

/**
 * November 2026 report fixture (LAK base). Out-of-range, expected, and soft-deleted records
 * sit next to the counted ones, so each exclusion is proven by the totals.
 */
function reportFixture(): Wedding
{
    $wedding = Wedding::factory()->create();
    $family = Category::factory()->revenue()->for($wedding)->create(['name' => 'Family Contribution']);
    $savings = Category::factory()->revenue()->for($wedding)->create(['name' => 'Personal Savings']);

    Revenue::factory()->for($wedding)->for($family)->received()->create(['amount' => '10000000.00', 'base_amount' => '10000000.00', 'received_date' => '2026-11-05']);
    Revenue::factory()->for($wedding)->for($savings)->received()->inCurrency(Currency::USD, '21850.00000000', '100.00')
        ->create(['base_amount' => '2185000.00', 'received_date' => '2026-11-10']);
    Revenue::factory()->for($wedding)->for($family)->received()->create(['amount' => '1000000.00', 'base_amount' => '1000000.00', 'received_date' => '2026-10-01']); // before
    Revenue::factory()->for($wedding)->for($family)->create(['amount' => '5000000.00', 'base_amount' => '5000000.00']); // expected
    Revenue::factory()->for($wedding)->for($savings)->received()->create(['amount' => '999.00', 'base_amount' => '999.00', 'received_date' => '2026-11-06'])->delete();

    $friends = GuestGroup::factory()->for($wedding)->create(['name' => 'Friends']);
    $groomFamily = GuestGroup::factory()->for($wedding)->create(['name' => "Groom's family"]);
    // Friends on both sides: one group line, two side lines.
    GiftEnvelope::factory()->for($wedding)->create(['guest_group_id' => $friends->id, 'side' => WeddingSide::Groom, 'amount' => '500000.00', 'received_date' => '2026-11-15']);
    GiftEnvelope::factory()->for($wedding)->create(['guest_group_id' => $friends->id, 'side' => WeddingSide::Bride, 'amount' => '300000.00', 'received_date' => '2026-11-16']);
    GiftEnvelope::factory()->for($wedding)->create(['guest_group_id' => $groomFamily->id, 'side' => WeddingSide::Groom, 'amount' => '1000000.00', 'received_date' => '2026-11-16']);
    GiftEnvelope::factory()->for($wedding)->create(['amount' => '700000.00', 'received_date' => '2026-12-01']); // after
    GiftEnvelope::factory()->for($wedding)->create(['amount' => '600000.00', 'received_date' => '2026-11-16'])->delete();

    $venue = Category::factory()->expense()->for($wedding)->create(['name' => 'Venue']);
    $attire = Category::factory()->expense()->for($wedding)->create(['name' => 'Attire']);
    $hall = Expense::factory()->for($wedding)->for($venue)->create();
    $dress = Expense::factory()->for($wedding)->for($attire)->create();
    $trashed = Expense::factory()->for($wedding)->for($venue)->create();

    $payer = fn (string $name) => Payer::factory()->for($wedding)->create(['name' => $name]);
    $mother = $payer('ແມ່ເຈົ້າບ່າວ');
    $bride = $payer('ເຈົ້າສາວ');
    $groom = $payer('ເຈົ້າບ່າວ');

    $pay = fn (Expense $expense, string $amount, string $date, ?Payer $by) => ExpensePayment::factory()->for($expense)
        ->create(['amount' => $amount, 'exchange_rate' => '1.00000000', 'paid_date' => $date, 'payer_id' => $by?->id]);
    $pay($hall, '20000000.00', '2026-11-02', $mother);
    $pay($hall, '5000000.00', '2026-11-20', null);
    $pay($dress, '3000000.00', '2026-11-12', $bride);
    $pay($dress, '1000000.00', '2026-10-30', $bride); // before
    $pay($trashed, '7000000.00', '2026-11-03', $groom);
    $trashed->delete();

    return $wedding;
}

it('reports received revenue and paid expenses of a period, by category and by payer type', function () {
    $wedding = reportFixture();
    $lak = fn (string $amount): array => ['amount' => $amount, 'currency' => 'LAK'];
    $payerId = fn (string $name): int => $wedding->payers()->where('name', $name)->value('id');
    $groupId = fn (string $name): int => $wedding->guestGroups()->where('name', $name)->value('id');

    $this->actingAs($wedding->user)
        ->getJson(route('v1.weddings.report', ['wedding' => $wedding, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30']))
        ->assertOk()
        ->assertJsonPath('data.period', ['from' => '2026-11-01', 'to' => '2026-11-30'])
        // 10,000,000 + 2,185,000 + envelopes 1,800,000; payments 20,000,000 + 5,000,000 + 3,000,000.
        ->assertJsonPath('data.totals', [
            'revenue_received' => $lak('13985000.00'),
            'gift_envelopes' => $lak('1800000.00'),
            'expenses_paid' => $lak('28000000.00'),
            'net' => $lak('-14015000.00'),
        ])
        ->assertJsonPath('data.revenue_by_category', [
            ['id' => $wedding->categories()->where('name', 'Family Contribution')->value('id'), 'name' => 'Family Contribution', 'amount' => $lak('10000000.00'), 'count' => 1, 'share_percent' => '71.51'],
            ['id' => $wedding->categories()->where('name', 'Personal Savings')->value('id'), 'name' => 'Personal Savings', 'amount' => $lak('2185000.00'), 'count' => 1, 'share_percent' => '15.62'],
        ])
        ->assertJsonPath('data.gift_envelopes_by_group', [
            ['id' => $groupId("Groom's family"), 'name' => "Groom's family", 'amount' => $lak('1000000.00'), 'count' => 1, 'share_percent' => '7.15'],
            ['id' => $groupId('Friends'), 'name' => 'Friends', 'amount' => $lak('800000.00'), 'count' => 2, 'share_percent' => '5.72'],
        ])
        ->assertJsonPath('data.gift_envelopes_by_side', [
            ['side' => 'groom', 'amount' => $lak('1500000.00'), 'count' => 2, 'share_percent' => '10.73'],
            ['side' => 'bride', 'amount' => $lak('300000.00'), 'count' => 1, 'share_percent' => '2.15'],
        ])
        ->assertJsonPath('data.expenses_by_category.0.name', 'Venue')
        ->assertJsonPath('data.expenses_by_category.0.amount', $lak('25000000.00'))
        ->assertJsonPath('data.expenses_by_category.0.count', 2)
        ->assertJsonPath('data.expenses_by_category.0.share_percent', '89.29')
        ->assertJsonPath('data.expenses_by_category.1.share_percent', '10.71')
        ->assertJsonPath('data.expenses_by_payer', [
            ['id' => $payerId('ແມ່ເຈົ້າບ່າວ'), 'name' => 'ແມ່ເຈົ້າບ່າວ', 'amount' => $lak('20000000.00'), 'count' => 1, 'share_percent' => '71.43'],
            ['id' => null, 'name' => null, 'amount' => $lak('5000000.00'), 'count' => 1, 'share_percent' => '17.86'],
            ['id' => $payerId('ເຈົ້າສາວ'), 'name' => 'ເຈົ້າສາວ', 'amount' => $lak('3000000.00'), 'count' => 1, 'share_percent' => '10.71'],
        ]);
});

it('keeps a renamed payer in one line: payments are grouped by payer id', function () {
    $wedding = reportFixture();
    $mother = $wedding->payers()->where('name', 'ແມ່ເຈົ້າບ່າວ')->firstOrFail();

    $this->actingAs($wedding->user)
        ->putJson(route('v1.weddings.payers.update', [$wedding, $mother]), ['name' => 'ແມ່ ຫຼ້າ'])
        ->assertOk();

    $this->getJson(route('v1.weddings.report', ['wedding' => $wedding, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30']))
        ->assertJsonPath('data.expenses_by_payer.0', [
            'id' => $mother->id, 'name' => 'ແມ່ ຫຼ້າ', 'amount' => ['amount' => '20000000.00', 'currency' => 'LAK'], 'count' => 1, 'share_percent' => '71.43',
        ]);
});

it('covers every date without a period', function () {
    $wedding = reportFixture();

    $this->actingAs($wedding->user)->getJson(route('v1.weddings.report', $wedding))
        ->assertOk()
        ->assertJsonPath('data.period', ['from' => null, 'to' => null])
        // + October revenue 1,000,000, December envelope 700,000 and October payment 1,000,000.
        ->assertJsonPath('data.totals.revenue_received.amount', '15685000.00')
        ->assertJsonPath('data.totals.expenses_paid.amount', '29000000.00');
});

it('answers zeros for a wedding without records', function () {
    $wedding = Wedding::factory()->create();

    $this->actingAs($wedding->user)->getJson(route('v1.weddings.report', $wedding))
        ->assertOk()
        ->assertJsonPath('data.totals.net', ['amount' => '0.00', 'currency' => 'LAK'])
        ->assertJsonPath('data.expenses_by_payer', []);
});

it('rejects a period that ends before it starts', function () {
    $wedding = Wedding::factory()->create();

    $this->actingAs($wedding->user)
        ->getJson(route('v1.weddings.report', ['wedding' => $wedding, 'date_from' => '2026-11-30', 'date_to' => '2026-11-01']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date_to');
});

it('runs a fixed number of queries whatever the number of records', function () {
    $wedding = reportFixture();
    $count = function () use ($wedding): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(FinancialReportService::class)->build($wedding, null, null);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($count())->toBe(FinancialReportService::QUERY_COUNT);

    ExpensePayment::factory()->for(Expense::factory()->for($wedding)->create())->count(15)->create();
    GiftEnvelope::factory()->for($wedding)->count(15)->create();

    expect($count())->toBe(FinancialReportService::QUERY_COUNT)->toBe(4);
});

it('exports the report as CSV with one row per breakdown line', function () {
    $wedding = reportFixture();

    $rows = csvRows($this->actingAs($wedding->user)
        ->get(route('v1.weddings.exports.report', ['wedding' => $wedding, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30']))
        ->assertOk());

    expect($rows[0])->toBe(['Section', 'Item', 'Count', 'Amount (LAK)', 'Share %'])
        ->and($rows[1])->toBe(['Period', '2026-11-01 – 2026-11-30', '', '', ''])
        ->and($rows[5])->toBe(['Totals', 'Net', '', "'-14015000.00", ''])
        ->and(array_values(array_filter($rows, fn (array $row) => $row[0] === 'Expenses by payer')))->toBe([
            ['Expenses by payer', 'ແມ່ເຈົ້າບ່າວ', '1', '20000000.00', '71.43'],
            ['Expenses by payer', 'not_specified', '1', '5000000.00', '17.86'],
            ['Expenses by payer', 'ເຈົ້າສາວ', '1', '3000000.00', '10.71'],
        ])
        ->and(array_values(array_filter($rows, fn (array $row) => $row[0] === 'Gift envelopes by side')))->toBe([
            ['Gift envelopes by side', 'groom', '2', '1500000.00', '10.73'],
            ['Gift envelopes by side', 'bride', '1', '300000.00', '2.15'],
        ]);
});
