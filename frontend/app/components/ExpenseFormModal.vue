<script setup lang="ts">
import * as z from 'zod'
import type { FormSubmitEvent } from '@nuxt/ui'
import type { Category, CurrencyCode, Expense, ExpensePayment, ExchangeRate, Payer, ResourceResponse } from '~/types/api'

/**
 * Quick entry: an expense is recorded once it is paid, with the amount actually paid and
 * the payment date. The backend stores the amount as both estimate and actual and keeps one
 * payment on that date in step, in the same transaction (docs/business-rules.md), so the
 * status derives to paid. Expenses with several payments keep their payments as they are:
 * only the details and amount can be edited here, the payments on the expense page.
 * An optional proof of payment is uploaded to the single payment right after the save.
 */
const props = defineProps<{
  weddingId: number
  categories: Category[]
  rates: ExchangeRate[]
  /** The wedding's payer list (Settings). */
  payers: Payer[]
  expense: Expense | null
}>()

const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [expense: Expense] }>()

const { t } = useI18n()
const categoryName = useCategoryName()
const api = useApi()
const toast = useToast()
const weddings = useWeddingsStore()
const base = computed(() => weddings.baseCurrency)
const today = computed(() => todayInAppTimezone())

interface ExpenseFormState {
  category_id: number | undefined
  description: string
  vendor_name: string
  currency: CurrencyCode
  amount: string
  paid_date: string
  /** Who handed over the money (a name), stored on the payment. */
  /** Payer id as a string, or NO_PAYER (selects cannot hold an empty value). */
  payer_id: string
  notes: string
  /** Proof of payment, uploaded to the payment after the save; null keeps the current one. */
  receipt: File | null | undefined
}

function blank(): ExpenseFormState {
  return {
    category_id: undefined,
    description: '',
    vendor_name: '',
    currency: base.value,
    amount: '',
    paid_date: today.value,
    payer_id: NO_PAYER,
    notes: '',
    receipt: null
  }
}

const state = reactive<ExpenseFormState>(blank())

/** Payments of the expense being edited; null until loaded (or for a new expense). */
const payments = ref<ExpensePayment[] | null>(null)
const loadingPayments = ref(false)
const hasPayments = computed(() => !!props.expense && /[1-9]/.test(props.expense.paid_amount.amount))
/** Several payments (instalments): the paid date is not synced from this form. */
const severalPayments = computed(() => (payments.value?.length ?? 0) > 1)
const receiptAccept = RECEIPT_TYPES.join(',')
/** Receipt already on the single payment, if any: a new file replaces it. */
const currentReceipt = computed(() => (payments.value?.length === 1 ? payments.value[0]!.receipt : null))

const schema = computed(() => z.object({
  category_id: z.number({ error: t('validation.required') }),
  description: z.string().trim().min(1, t('validation.required')).max(255, t('validation.max', { max: 255 })),
  vendor_name: z.string().max(150, t('validation.max', { max: 150 })),
  currency: z.enum(['LAK', 'USD', 'THB']),
  amount: z.string()
    .regex(amountPattern(state.currency), t('validation.money'))
    .refine(value => /[1-9]/.test(value), t('validation.positive')),
  paid_date: severalPayments.value
    ? z.string()
    : z.string()
        .regex(/^\d{4}-\d{2}-\d{2}$/, t('validation.required'))
        .refine(value => value <= today.value, t('payments.form.notInFuture')),
  payer_id: z.string(),
  notes: z.string().max(5000, t('validation.max', { max: 5000 })),
  receipt: z.instanceof(File).nullish().superRefine((file, context) => {
    const problem = file ? receiptFileProblem(file) : null

    if (problem) {
      context.addIssue({ code: 'custom', message: t(problem.key, problem) })
    }
  })
}))

type Schema = z.output<typeof schema.value>

const form = useTemplateRef('form')
const submitting = ref(false)

const categoryItems = computed(() => props.categories.map(category => ({ value: category.id, label: categoryName(category.name) })))

async function loadPayments(expense: Expense): Promise<void> {
  if (expense.payments) {
    payments.value = expense.payments
  } else if (!hasPayments.value) {
    payments.value = []
  } else {
    // Fallback when the caller passed an expense without its payments.
    loadingPayments.value = true
    try {
      const { data } = await api.get<ResourceResponse<Expense>>(`/weddings/${props.weddingId}/expenses/${expense.id}`)
      payments.value = data.payments ?? []
    } finally {
      loadingPayments.value = false
    }
  }

  if (payments.value.length === 1) {
    state.paid_date = payments.value[0]!.paid_date
    state.payer_id = payments.value[0]!.payer_id ? String(payments.value[0]!.payer_id) : NO_PAYER
  }
}

watch(open, (isOpen) => {
  if (!isOpen) {
    return
  }

  const expense = props.expense
  payments.value = null
  Object.assign(state, expense
    ? {
        category_id: expense.category_id,
        description: expense.description,
        vendor_name: expense.vendor_name ?? '',
        currency: expense.currency,
        amount: (expense.actual_amount ?? expense.estimated_amount).amount,
        paid_date: '',
        payer_id: NO_PAYER,
        notes: expense.notes ?? '',
        receipt: null
      }
    : blank())

  if (expense) {
    loadPayments(expense)
  }
})

// The paid base amount uses the payment's rate: the stored one while its date is unchanged,
// otherwise the rate effective on the new paid date.
const snapshot = computed(() => {
  const payment = payments.value?.length === 1 ? payments.value[0]! : null

  return payment && payment.paid_date === state.paid_date ? payment.exchange_rate : null
})

/**
 * A second request after the save: the receipt needs the payment id. The expense is already
 * saved when this runs, so a failure only warns; the receipt can be attached from the list.
 */
async function uploadReceipt(expenseId: number, paymentId: number, file: File): Promise<void> {
  const body = new FormData()
  body.append('receipt', file)

  try {
    await api.upload(receiptUrl(props.weddingId, expenseId, paymentId), body, () => {})
  } catch (error) {
    toast.add({
      title: t('receipts.uploadAfterSaveFailed'),
      description: error instanceof ApiValidationError ? (error.errors.receipt?.[0] ?? error.message) : undefined,
      color: 'warning',
      icon: 'i-lucide-triangle-alert'
    })
  }
}

async function onSubmit(event: FormSubmitEvent<Schema>): Promise<void> {
  submitting.value = true
  const data = event.data
  // One amount: what was paid is both the estimate and the actual.
  const payload: Record<string, unknown> = {
    category_id: data.category_id,
    description: data.description,
    vendor_name: data.vendor_name || null,
    estimated_amount: data.amount,
    actual_amount: data.amount,
    notes: data.notes || null
  }

  if (!severalPayments.value) {
    payload.paid_date = data.paid_date
    payload.payer_id = data.payer_id === NO_PAYER ? null : Number(data.payer_id)
  }
  if (!hasPayments.value) {
    payload.currency = data.currency
  }

  try {
    const { data: saved } = props.expense
      ? await api.patch<ResourceResponse<Expense>>(`/weddings/${props.weddingId}/expenses/${props.expense.id}`, payload)
      : await api.post<ResourceResponse<Expense>>(`/weddings/${props.weddingId}/expenses`, payload)

    // The receipt belongs to the payment the save just created or updated.
    const payment = saved.payments?.length === 1 ? saved.payments[0]! : null
    if (data.receipt && payment) {
      await uploadReceipt(saved.id, payment.id, data.receipt)
    }

    open.value = false
    emit('saved', saved)
  } catch (error) {
    if (error instanceof ApiValidationError) {
      // The form has one amount field, which also holds the currency picker.
      form.value?.setErrors(toFormErrors(error, {
        currency: 'amount',
        estimated_amount: 'amount',
        actual_amount: 'amount'
      }))
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <UModal
    v-model:open="open"
    :title="expense ? $t('expenses.form.editTitle') : $t('expenses.form.createTitle')"
  >
    <template #body>
      <UForm
        id="expense-form"
        ref="form"
        novalidate
        :schema="schema"
        :state="state"
        class="space-y-4"
        @submit="onSubmit"
      >
        <UFormField
          :label="$t('fields.category')"
          name="category_id"
          required
        >
          <USelect
            v-model="state.category_id"
            :items="categoryItems"
            :placeholder="$t('fields.chooseCategory')"
            class="w-full"
          />
        </UFormField>

        <UFormField
          :label="$t('expenses.fields.description')"
          name="description"
          required
        >
          <UInput
            v-model="state.description"
            class="w-full"
          />
        </UFormField>

        <UFormField
          :label="$t('expenses.fields.vendor')"
          name="vendor_name"
        >
          <UInput
            v-model="state.vendor_name"
            class="w-full"
          />
        </UFormField>

        <UFormField
          :label="$t('expenses.fields.amountPaid')"
          :help="hasPayments ? $t('expenses.form.currencyLocked') : undefined"
          name="amount"
          required
        >
          <MoneyInput
            v-model="state.amount"
            v-model:currency="state.currency"
            :currency-editable="!hasPayments"
          />
        </UFormField>

        <div class="grid gap-4 sm:grid-cols-2">
          <UFormField
            :label="$t('payments.fields.paidDate')"
            :help="severalPayments ? $t('expenses.form.severalPayments') : undefined"
            name="paid_date"
            :required="!severalPayments"
          >
            <DateInput
              v-model="state.paid_date"
              :max="today"
              :disabled="severalPayments || loadingPayments"
            />
          </UFormField>

          <!-- Instalments each have their own payer, edited on the expense page. -->
          <UFormField
            v-if="!severalPayments"
            :label="$t('payments.fields.payer')"
            name="payer_id"
          >
            <PayerSelect
              v-model="state.payer_id"
              :wedding-id="weddingId"
              :payers="payers"
              :disabled="loadingPayments"
            />
          </UFormField>
        </div>

        <RatePreview
          :wedding-id="weddingId"
          :currency="state.currency"
          :base="base"
          :date="state.paid_date || today"
          :rates="rates"
          :snapshot="snapshot"
          :amounts="[{ label: $t('expenses.fields.amountPaid'), amount: state.amount }]"
        />

        <!-- Instalments have one receipt per payment, managed on the expense page. -->
        <UFormField
          v-if="!severalPayments"
          :label="$t('receipts.column')"
          :help="currentReceipt ? $t('receipts.replaceHint', { name: currentReceipt.original_name }) : undefined"
          name="receipt"
        >
          <UFileUpload
            v-model="state.receipt"
            :accept="receiptAccept"
            :label="$t('receipts.drop')"
            :description="$t('receipts.limits')"
            icon="i-lucide-paperclip"
            layout="list"
            class="w-full"
          />
        </UFormField>

        <UFormField
          :label="$t('fields.notes')"
          name="notes"
        >
          <UTextarea
            v-model="state.notes"
            :rows="2"
            class="w-full"
          />
        </UFormField>
      </UForm>
    </template>

    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton
          :label="$t('common.cancel')"
          color="neutral"
          variant="ghost"
          @click="open = false"
        />
        <UButton
          type="submit"
          form="expense-form"
          :label="$t('common.save')"
          :loading="submitting"
          :disabled="loadingPayments"
        />
      </div>
    </template>
  </UModal>
</template>
