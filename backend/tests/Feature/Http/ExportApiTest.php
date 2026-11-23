<?php

use App\Enums\Currency;
use App\Enums\GuestGroup;
use App\Models\Category;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GiftEnvelope;
use App\Models\Payer;
use App\Models\Revenue;
use App\Models\Wedding;
use App\Services\RecordsCsvExporter;

beforeEach(fn () => $this->travelTo('2026-11-18 09:00'));

it('exports revenues with original amount, currency, rate and base amount', function () {
    $wedding = Wedding::factory()->create(['name' => 'Vanh & Noy']);
    $category = Category::factory()->revenue()->for($wedding)->create(['name' => 'ຂອງຂວັນ']);
    $revenue = Revenue::factory()->for($wedding)->for($category)->inCurrency(Currency::USD, '21850.00000000', '1500.00')
        ->create(['source' => 'ພໍ່ແມ່ເຈົ້າບ່າວ', 'expected_date' => '2026-12-01', 'notes' => null]);
    Revenue::factory()->for($wedding)->create()->delete();
    Revenue::factory()->create(); // another wedding

    $response = $this->actingAs($wedding->user)->get(route('v1.weddings.exports.revenues', $wedding))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', "attachment; filename=vanh-noy-revenues-2026-11-18.csv; filename*=utf-8''Vanh-%26-Noy-revenues-2026-11-18.csv")
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect(csvRows($response))->toBe([
        ['ID', 'Category', 'Source', 'Status', 'Expected date', 'Received date', 'Payment method',
            'Amount', 'Currency', 'Exchange rate', 'Base amount (LAK)', 'Notes'],
        [(string) $revenue->id, 'ຂອງຂວັນ', 'ພໍ່ແມ່ເຈົ້າບ່າວ', 'expected', '2026-12-01', '', '',
            '1500.00', 'USD', '21850.00000000', '32775000.00', ''],
    ]);
});

it('exports gift envelopes in the base currency, escaping formulas', function () {
    $wedding = Wedding::factory()->create(['name' => 'Vanh & Noy']);
    $envelope = GiftEnvelope::factory()->for($wedding)->create([
        'full_name' => 'ທ້າວ ບຸນມີ', 'amount' => '500000.00', 'guest_group' => GuestGroup::Friends,
        'received_date' => '2027-02-20', 'notes' => '=HYPERLINK("x")',
    ]);
    GiftEnvelope::factory()->for($wedding)->create()->delete();
    GiftEnvelope::factory()->create(); // another wedding

    $response = $this->actingAs($wedding->user)->get(route('v1.weddings.exports.gift-envelopes', $wedding))
        ->assertOk()
        ->assertHeader('Content-Disposition', "attachment; filename=vanh-noy-gift-envelopes-2026-11-18.csv; filename*=utf-8''Vanh-%26-Noy-gift-envelopes-2026-11-18.csv");

    expect(csvRows($response))->toBe([
        ['ID', 'Full name', 'Guest group', 'Received date', 'Amount (LAK)', 'Notes'],
        [(string) $envelope->id, 'ທ້າວ ບຸນມີ', 'friends', '2027-02-20', '500000.00', '\'=HYPERLINK("x")'],
    ]);
});

it('exports only expense payments, each with its original amount, rate and base amount', function () {
    $wedding = Wedding::factory()->create();
    $category = Category::factory()->expense()->for($wedding)->create(['name' => 'Venue']);
    $expense = Expense::factory()->for($wedding)->for($category)->inCurrency(Currency::THB, '620.00000000', '30000.00')
        ->invoiced('32000.00')
        ->create(['description' => 'ຫ້ອງຈັດງານ', 'vendor_name' => 'Don Chan Palace', 'notes' => 'Deposit first']);
    $payment = ExpensePayment::factory()->for($expense)->create([
        'amount' => '10000.00', 'exchange_rate' => '615.00000000', 'paid_date' => '2026-11-10', 'payment_method' => 'cash',
        'payer_id' => ($payer = Payer::factory()->for($wedding)->create(['name' => 'ແມ່ເຈົ້າບ່າວ']))->id, 'notes' => null,
    ]);
    // Nothing paid: not exported.
    Expense::factory()->for($wedding)->create();
    // Payment of a soft-deleted expense: not exported.
    $trashed = Expense::factory()->for($wedding)->create();
    ExpensePayment::factory()->for($trashed)->create();
    $trashed->delete();

    $rows = csvRows($this->actingAs($wedding->user)->get(route('v1.weddings.exports.expenses', $wedding))->assertOk());

    expect($rows)->toBe([
        ['Payment ID', 'Expense ID', 'Paid date', 'Payer ID', 'Payer', 'Category', 'Description', 'Vendor', 'Payment method',
            'Amount', 'Currency', 'Exchange rate', 'Base amount (LAK)', 'Notes', 'Payment notes'],
        [(string) $payment->id, (string) $expense->id, '2026-11-10', (string) $payer->id, 'ແມ່ເຈົ້າບ່າວ', 'Venue', 'ຫ້ອງຈັດງານ', 'Don Chan Palace', 'cash',
            '10000.00', 'THB', '615.00000000', '6150000.00', 'Deposit first', ''],
    ]);
});

it('names the file after the wedding and the export date, keeping Lao text', function (string $name, string $fileName, string $fallback) {
    $wedding = Wedding::factory()->create(['name' => $name]);
    $fallback = str_replace('{id}', (string) $wedding->id, $fallback);

    $this->actingAs($wedding->user)->get(route('v1.weddings.exports.expenses', $wedding))
        ->assertOk()
        ->assertHeader('Content-Disposition', "attachment; filename={$fallback}-expenses-2026-11-18.csv; filename*=utf-8''".rawurlencode("{$fileName}-expenses-2026-11-18.csv"));
})->with([
    'Lao name, no ASCII fallback left' => ['ງານແຕ່ງ ວັນ ແລະ ນ້ອຍ', 'ງານແຕ່ງ-ວັນ-ແລະ-ນ້ອຍ', 'wedding-{id}'],
    'characters file systems refuse' => ['A/B: "100%" <party>?', 'A-B-100-party', 'ab-100-party'],
]);

it('replaces every character Windows refuses and control characters in file names', function (string $name, string $expected) {
    expect(RecordsCsvExporter::fileNamePart($name, 7))->toBe($expected);
})->with([
    'slash' => ['Vanh/Noy', 'Vanh-Noy'],
    'backslash' => ['Vanh\\Noy', 'Vanh-Noy'],
    'colon' => ['Vanh:Noy', 'Vanh-Noy'],
    'asterisk' => ['Vanh*Noy', 'Vanh-Noy'],
    'question mark' => ['Vanh?Noy', 'Vanh-Noy'],
    'double quote' => ['Vanh"Noy', 'Vanh-Noy'],
    'less than' => ['Vanh<Noy', 'Vanh-Noy'],
    'greater than' => ['Vanh>Noy', 'Vanh-Noy'],
    'pipe' => ['Vanh|Noy', 'Vanh-Noy'],
    'percent' => ['Vanh%Noy', 'Vanh-Noy'],
    'tab, newline, NUL' => ["Vanh\t\n\0Noy", 'Vanh-Noy'],
    'DEL and C1 controls' => ["Vanh\u{7F}\u{85}Noy", 'Vanh-Noy'],
    'zero-width and bidi marks' => ["Vanh\u{200B}\u{202E}Noy", 'Vanh-Noy'],
    'path traversal' => ['../../etc/passwd', 'etc-passwd'],
    'Lao kept' => ['ງານແຕ່ງ: ວັນ*ນ້ອຍ', 'ງານແຕ່ງ-ວັນ-ນ້ອຍ'],
    'nothing left' => ['/:*?', 'wedding-7'],
]);

it('lets the SPA read the file name across origins', function () {
    $wedding = Wedding::factory()->create();

    $this->actingAs($wedding->user)
        ->get(route('v1.weddings.exports.revenues', $wedding), ['Origin' => config('cors.allowed_origins')[0]])
        ->assertOk()
        ->assertHeader('Access-Control-Expose-Headers', 'Content-Disposition');
});

it('neutralizes spreadsheet formulas in text cells', function () {
    $wedding = Wedding::factory()->create();
    ExpensePayment::factory()->for(Expense::factory()->for($wedding)->create([
        'description' => '=HYPERLINK("http://evil.example","Click")',
        'vendor_name' => '@SUM(1+1)*cmd|\' /C calc\'!A0',
        'notes' => '+1+2',
    ]))->create(['payer_id' => Payer::factory()->for($wedding)->create(['name' => '=cmd'])->id]);
    ExpensePayment::factory()->for(Expense::factory()->for($wedding)->create([
        'description' => '-2+3', 'vendor_name' => "\tTabbed", 'notes' => 'Plain = safe',
    ]))->create(['payer_id' => Payer::factory()->for($wedding)->create(['name' => 'Bride'])->id]);

    $rows = csvRows($this->actingAs($wedding->user)->get(route('v1.weddings.exports.expenses', $wedding)));

    expect([$rows[1][4], $rows[1][6], $rows[1][7], $rows[1][13]])->toBe(["'=cmd", '\'=HYPERLINK("http://evil.example","Click")', '\'@SUM(1+1)*cmd|\' /C calc\'!A0', "'+1+2"])
        ->and([$rows[2][4], $rows[2][6], $rows[2][7], $rows[2][13]])->toBe(['Bride', "'-2+3", "'\tTabbed", 'Plain = safe']);
});

it('escapes only cells that start with a formula character', function (string $cell, string $expected) {
    expect(RecordsCsvExporter::escape($cell))->toBe($expected);
})->with([
    ['=1+1', "'=1+1"],
    ['+1', "'+1"],
    ['-1', "'-1"],
    ['@A1', "'@A1"],
    ["\r=1", "'\r=1"],
    ['1500.00', '1500.00'],
    ['a=b', 'a=b'],
    ['', ''],
]);

it('streams large exports without changing the output', function () {
    $wedding = Wedding::factory()->create();
    $category = Category::factory()->revenue()->for($wedding)->create();
    Revenue::factory()->for($wedding)->for($category)->count(1100)->create();

    $rows = csvRows($this->actingAs($wedding->user)->get(route('v1.weddings.exports.revenues', $wedding)));

    expect($rows)->toHaveCount(1101)
        ->and(array_column(array_slice($rows, 1), 0))->toBe($wedding->revenues()->orderBy('id')->pluck('id')->map(fn (int $id) => (string) $id)->all());
});

it('rate limits exports per user', function () {
    $wedding = Wedding::factory()->create();
    $this->actingAs($wedding->user);

    foreach (range(1, 10) as $attempt) {
        $this->get(route('v1.weddings.exports.expenses', $wedding))->assertOk();
    }

    $this->get(route('v1.weddings.exports.revenues', $wedding))->assertTooManyRequests();
});
