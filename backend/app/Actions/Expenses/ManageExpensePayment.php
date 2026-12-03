<?php

namespace App\Actions\Expenses;

use App\Exceptions\MissingExchangeRateException;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\ExpensePaymentReceipt;
use App\Services\CurrencyConversionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

use function Illuminate\Support\enum_value;

/**
 * The only write path for expense payments: create, update and delete all go through here,
 * so the cached expenses.paid_amount / base_paid_amount and the derived status can never
 * drift from the payments table.
 *
 * Each operation runs in one transaction and first locks the expense row, so concurrent
 * payments on the same expense are serialized.
 */
final class ManageExpensePayment
{
    /** Receipt files one payment may hold (decided 2026-12-01), e.g. one photo per invoice page. */
    public const int MAX_RECEIPTS = 5;

    public function __construct(private readonly CurrencyConversionService $conversion) {}

    /**
     * @param  array{amount: string, paid_date: string, payment_method?: ?string, notes?: ?string, currency?: string}  $data
     *
     * @throws ValidationException when the payment currency differs from the expense currency
     * @throws MissingExchangeRateException
     */
    public function create(Expense $expense, array $data): ExpensePayment
    {
        return DB::transaction(function () use ($expense, $data): ExpensePayment {
            $expense = $this->lockExpense($expense->getKey());
            $this->ensureExpenseCurrency($expense, $data);
            $this->ensurePayerOfWedding($expense, $data);

            $payment = $expense->payments()->make(Arr::except($data, 'currency'));
            $payment->currency = $expense->currency;
            $this->snapshotRate($expense, $payment);
            $payment->save();

            $expense->refreshPaymentTotals();

            return $this->withRelations($payment, $expense);
        });
    }

    /**
     * A new paid_date takes a new rate snapshot. A corrected amount on the same date keeps the
     * original rate, so later edits in Settings never leak into an existing payment.
     *
     * @param  array{amount?: string, paid_date?: string, payment_method?: ?string, notes?: ?string, currency?: string}  $data
     *
     * @throws ValidationException when the payment currency differs from the expense currency
     * @throws MissingExchangeRateException
     */
    public function update(ExpensePayment $payment, array $data): ExpensePayment
    {
        return DB::transaction(function () use ($payment, $data): ExpensePayment {
            $expense = $this->lockExpense($payment->expense_id);
            $this->ensureExpenseCurrency($expense, $data);
            $this->ensurePayerOfWedding($expense, $data);

            $payment = ExpensePayment::query()->lockForUpdate()->findOrFail($payment->getKey());
            $payment->fill(Arr::except($data, 'currency'));

            if ($payment->isDirty('paid_date')) {
                $this->snapshotRate($expense, $payment);
            } elseif ($payment->isDirty('amount')) {
                $payment->base_amount = $this->conversion->convert($payment->amount, $payment->exchange_rate);
            }

            $payment->save();

            $expense->refreshPaymentTotals();

            return $this->withRelations($payment, $expense);
        });
    }

    /**
     * Add one uploaded receipt (already validated for MIME type and size) to the payment, up to
     * MAX_RECEIPTS files. The file is written first under a random name; if the limit is reached
     * or the database insert fails, it is removed again, so no orphan is left on the disk.
     *
     * The count is checked with the payment row locked, so two uploads racing for the last
     * free slot cannot both win.
     *
     * @throws ValidationException when the payment already holds MAX_RECEIPTS files
     */
    public function attachReceipt(ExpensePayment $payment, UploadedFile $file): ExpensePayment
    {
        $disk = Storage::disk('receipts');
        // Random file name from putFile(): the client's file name never becomes part of a path.
        $path = $disk->putFile("payments/{$payment->getKey()}", $file);

        if ($path === false) {
            throw new RuntimeException('The receipt could not be stored.');
        }

        try {
            return DB::transaction(function () use ($payment, $file, $path): ExpensePayment {
                $expense = $this->lockExpense($payment->expense_id);
                $payment = ExpensePayment::query()->lockForUpdate()->findOrFail($payment->getKey());

                if ($payment->receipts()->count() >= self::MAX_RECEIPTS) {
                    throw ValidationException::withMessages([
                        'receipt' => __('A payment can have at most :max receipt files.', ['max' => self::MAX_RECEIPTS]),
                    ]);
                }

                $receipt = $payment->receipts()->make();
                $receipt->forceFill([
                    'path' => $path,
                    // Display name only; never used to build a path.
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ])->save();

                return $this->withRelations($payment, $expense);
            });
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }
    }

    /**
     * Remove one receipt file. The row goes in the transaction, the file only after the commit.
     */
    public function removeReceipt(ExpensePaymentReceipt $receipt): ExpensePayment
    {
        [$payment, $path] = DB::transaction(function () use ($receipt): array {
            $payment = ExpensePayment::query()->findOrFail($receipt->expense_payment_id);
            $expense = $this->lockExpense($payment->expense_id);
            $payment = ExpensePayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            $receipt = $payment->receipts()->lockForUpdate()->findOrFail($receipt->getKey());
            $receipt->delete();

            return [$this->withRelations($payment, $expense), $receipt->path];
        });

        Storage::disk('receipts')->delete($path);

        return $payment;
    }

    public function delete(ExpensePayment $payment): void
    {
        $receiptPaths = DB::transaction(function () use ($payment): array {
            $expense = $this->lockExpense($payment->expense_id);

            $payment = ExpensePayment::query()->lockForUpdate()->findOrFail($payment->getKey());
            $receiptPaths = $payment->receipts()->pluck('path')->all();
            // Receipt rows go with it (cascading FK).
            $payment->delete();

            $expense->refreshPaymentTotals();

            return $receiptPaths;
        });

        // Only after the commit: a rolled-back transaction cannot bring a deleted file back.
        if ($receiptPaths !== []) {
            Storage::disk('receipts')->delete($receiptPaths);
        }
    }

    /**
     * What every payment response shows: the expense (for the base currency), who paid and the
     * receipt files.
     */
    private function withRelations(ExpensePayment $payment, Expense $expense): ExpensePayment
    {
        return $payment->setRelation('expense', $expense)->load(['payer', 'receipts']);
    }

    private function lockExpense(int $expenseId): Expense
    {
        return Expense::query()->with('wedding')->lockForUpdate()->findOrFail($expenseId);
    }

    /**
     * Status and outstanding balance are derived in the expense currency, so a payment in any
     * other currency is rejected rather than converted. (A composite FK backs this in the DB.)
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensureExpenseCurrency(Expense $expense, array $data): void
    {
        if (! array_key_exists('currency', $data)) {
            return;
        }

        if (enum_value($data['currency']) !== $expense->currency->value) {
            throw ValidationException::withMessages([
                'currency' => __('Payments must be in the expense currency (:currency).', ['currency' => $expense->currency->value]),
            ]);
        }
    }

    /**
     * A payer_id from a request must be one of the expense's wedding's payers. Payments carry no
     * wedding_id, so no foreign key can enforce this; without the check a payment could point
     * at another user's payer (IDOR). One message for every failure, so a foreign id is never
     * confirmed.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function ensurePayerOfWedding(Expense $expense, array $data): void
    {
        $payerId = $data['payer_id'] ?? null;

        if ($payerId === null) {
            return;
        }

        if (! is_numeric($payerId) || ! $expense->wedding->payers()->whereKey((int) $payerId)->exists()) {
            throw ValidationException::withMessages([
                'payer_id' => __("The selected payer is not one of this wedding's payers."),
            ]);
        }
    }

    /**
     * Snapshot the rate effective on the payment date and the resulting base amount.
     *
     * @throws MissingExchangeRateException
     */
    private function snapshotRate(Expense $expense, ExpensePayment $payment): void
    {
        $rate = $this->conversion->rateToBase($expense->wedding, $expense->currency, $payment->paid_date);

        $payment->exchange_rate = (string) $rate;
        $payment->base_amount = $this->conversion->convert($payment->amount, $rate);
    }
}
