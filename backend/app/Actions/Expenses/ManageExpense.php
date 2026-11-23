<?php

namespace App\Actions\Expenses;

use App\Actions\Categories\EnsureCategoryMatches;
use App\Enums\CategoryType;
use App\Enums\ExpenseStatus;
use App\Exceptions\MissingExchangeRateException;
use App\Models\Expense;
use App\Models\Wedding;
use App\Services\CurrencyConversionService;
use BcMath\Number;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\enum_value;

/**
 * Creates, updates and deletes expenses with their rate snapshot (docs/business-rules.md):
 * - the rate is taken on the day the expense is saved and shared by estimate and actual;
 * - a new snapshot is taken only when the currency changes (blocked once payments exist);
 * - amount edits, including setting actual_amount later, reuse the stored rate.
 * Status is user-settable only as planned / booked / cancelled; after every update the
 * payment-derived status is recomputed, so a new actual_amount can turn it into paid.
 */
final class ManageExpense
{
    public function __construct(
        private readonly CurrencyConversionService $conversion,
        private readonly EnsureCategoryMatches $ensureCategory,
        private readonly ManageExpensePayment $payments,
    ) {}

    /** Quick-entry fields stored on the expense's payment, not on the expense. */
    private const array PAYMENT_FIELDS = ['payer_id'];

    /**
     * With a paid_date (quick entry), the expense is recorded as already paid: one payment of
     * actual_amount on that date (and payer_id, who paid) is created in the same transaction, so
     * the status derives to paid.
     *
     * @param  array<string, mixed>  $data  validated input; never exchange_rate, base_* or paid amounts
     *
     * @throws ValidationException
     * @throws MissingExchangeRateException
     */
    public function create(Wedding $wedding, array $data): Expense
    {
        $this->ensureUserSettableStatus($data);
        $paidDate = Arr::pull($data, 'paid_date');
        $paymentFields = Arr::only($data, self::PAYMENT_FIELDS);
        Arr::forget($data, self::PAYMENT_FIELDS);

        return DB::transaction(function () use ($wedding, $data, $paidDate, $paymentFields): Expense {
            $wedding = $this->lockWedding($wedding->getKey());
            $this->ensureCategory->handle($wedding, $data['category_id'] ?? null, CategoryType::Expense);

            $expense = $wedding->expenses()->make($data);
            $expense->setRelation('wedding', $wedding);

            if (! array_key_exists('currency', $data)) {
                $expense->currency = $wedding->base_currency;
            }

            $this->snapshot($wedding, $expense);
            $expense->save();

            if ($paidDate !== null) {
                $this->payments->create($expense, ['amount' => $expense->actual_amount, 'paid_date' => $paidDate, ...$paymentFields]);
            }

            return $expense;
        });
    }

    /**
     * @param  array<string, mixed>  $data  validated input; never exchange_rate, base_* or paid amounts
     *
     * @throws ValidationException
     * @throws MissingExchangeRateException
     */
    public function update(Expense $expense, array $data): Expense
    {
        $this->ensureUserSettableStatus($data);
        $syncPayment = array_key_exists('paid_date', $data);
        // Payer fields only arrive together with paid_date (the Form Request excludes them otherwise).
        $paymentFields = Arr::only($data, self::PAYMENT_FIELDS);
        $paidDate = Arr::pull($data, 'paid_date');
        Arr::forget($data, self::PAYMENT_FIELDS);

        return DB::transaction(function () use ($expense, $data, $syncPayment, $paidDate, $paymentFields): Expense {
            $wedding = $this->lockWedding($expense->wedding_id);
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->getKey());
            $expense->setRelation('wedding', $wedding);

            if (array_key_exists('category_id', $data)) {
                $this->ensureCategory->handle($wedding, $data['category_id'], CategoryType::Expense);
            }

            $expense->fill($data);

            if ($expense->isDirty('currency')) {
                $this->ensureNoPayments($expense);
                $this->snapshot($wedding, $expense);
            } elseif ($expense->isDirty(['estimated_amount', 'actual_amount'])) {
                $this->convertAmounts($expense, new Number($expense->exchange_rate));
            }

            $expense->save();

            if ($syncPayment) {
                $this->syncSinglePayment($expense, $paidDate, $paymentFields);
            }

            $expense->refreshPaymentTotals();

            return $expense;
        });
    }

    /**
     * Quick-entry edit: keeps the expense's only payment equal to actual_amount on paid_date
     * (creating it when there is none). Expenses with several payments are managed per payment.
     *
     * @param  array{payer_id?: ?int}  $paymentFields  other payment fields sent with the edit
     *
     * @throws ValidationException
     * @throws MissingExchangeRateException
     */
    private function syncSinglePayment(Expense $expense, ?string $paidDate, array $paymentFields): void
    {
        $payments = $expense->payments()->limit(2)->get();

        if ($payments->count() > 1) {
            throw ValidationException::withMessages([
                'paid_date' => __('This expense has several payments; edit them one by one.'),
            ]);
        }

        if ($paidDate === null || $expense->actual_amount === null) {
            throw ValidationException::withMessages([
                'paid_date' => __('A paid date and an actual amount are required to record the payment.'),
            ]);
        }

        $data = ['amount' => $expense->actual_amount, 'paid_date' => $paidDate, ...$paymentFields];

        if ($payments->isEmpty()) {
            $this->payments->create($expense, $data);
        } else {
            $this->payments->update($payments->first(), $data);
        }
    }

    /**
     * Soft delete: the record leaves every total but stays available for audit and restore.
     * Its payments stay attached and come back with it.
     */
    public function delete(Expense $expense): void
    {
        $expense->delete();
    }

    /**
     * Shared lock: many records can be written at once, but never while UpdateWedding is
     * changing base_currency under its exclusive lock.
     */
    private function lockWedding(int $weddingId): Wedding
    {
        return Wedding::query()->sharedLock()->findOrFail($weddingId);
    }

    /**
     * Messages shared with the expense Form Requests, which run first: without them the
     * user would read Laravel's "The selected status is invalid." instead.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'status.in' => __('Status can be planned, booked or cancelled. Partially paid and paid follow from payments.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensureUserSettableStatus(array $data): void
    {
        if (! array_key_exists('status', $data)) {
            return;
        }

        $status = ExpenseStatus::tryFrom((string) enum_value($data['status']));

        if ($status === null || ! $status->isUserSettable()) {
            throw ValidationException::withMessages([
                'status' => self::messages()['status.in'],
            ]);
        }
    }

    /**
     * Payments must stay in the expense currency (paid vs actual is compared in it).
     *
     * @throws ValidationException
     */
    private function ensureNoPayments(Expense $expense): void
    {
        if ($expense->payments()->exists()) {
            throw ValidationException::withMessages([
                'currency' => __('The currency cannot change once payments are recorded.'),
            ]);
        }
    }

    /**
     * Rate of the day the snapshot is taken: creation day, or the day the currency is changed.
     *
     * @throws MissingExchangeRateException
     */
    private function snapshot(Wedding $wedding, Expense $expense): void
    {
        $rate = $this->conversion->rateToBase($wedding, $expense->currency, now());

        $expense->exchange_rate = (string) $rate;
        $this->convertAmounts($expense, $rate);
    }

    private function convertAmounts(Expense $expense, Number $rate): void
    {
        $expense->base_estimated_amount = $this->conversion->convert($expense->estimated_amount, $rate);
        $expense->base_actual_amount = $expense->actual_amount === null
            ? null
            : $this->conversion->convert($expense->actual_amount, $rate);
    }
}
