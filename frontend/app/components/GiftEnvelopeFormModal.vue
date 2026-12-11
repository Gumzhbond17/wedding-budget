<script setup lang="ts">
import * as z from 'zod'
import type { FormSubmitEvent } from '@nuxt/ui'
import type { GiftEnvelope, GuestGroup, ResourceResponse, WeddingSide } from '~/types/api'

/**
 * Create or edit a gift envelope. The amount is always in the wedding's base currency, so
 * there is no currency picker and no rate preview.
 *
 * Envelopes are entered in batches after the wedding: "Save and add another" keeps the group,
 * side and date, clears the rest and stays open, so a stack of cards is typed without reopening.
 *
 * The side (groom's or bride's) is separate from the group, so "Friends" can be on either side.
 *
 * Only the name is required. An envelope saved without an amount or a date is a draft: it is
 * listed with a badge and counts in no total until completed (docs/business-rules.md).
 */
const props = defineProps<{
  weddingId: number
  envelope: GiftEnvelope | null
  /** Date suggested for a new envelope (the wedding day, else today). */
  defaultDate: string
  /** The wedding's guest groups (Settings), in order. */
  groups: GuestGroup[]
  /** Group suggested for a new envelope: the last one used, else none. */
  defaultGroupId: number | null
  /** Side suggested for a new envelope: the last one used, else not specified. */
  defaultSide: WeddingSide | null
}>()

const open = defineModel<boolean>('open', { default: false })
const emit = defineEmits<{ saved: [envelope: GiftEnvelope] }>()

const { t } = useI18n()
const api = useApi()
const groupName = useGuestGroupName()
const weddings = useWeddingsStore()
const base = computed(() => weddings.baseCurrency)

interface EnvelopeFormState {
  full_name: string
  /** Empty: not entered yet. */
  amount: string
  /** Group id as a string, or NO_GROUP (selects cannot hold an empty value). */
  guest_group_id: string
  /** 'groom' | 'bride', or NO_SIDE (radio groups cannot hold an empty value). */
  side: SideOption
  /** Empty: not entered yet. */
  received_date: string
  notes: string
}

const state = reactive<EnvelopeFormState>(blank())

function groupValue(id: number | null | undefined): string {
  return id == null ? NO_GROUP : String(id)
}

function blank(): EnvelopeFormState {
  return { full_name: '', amount: '', guest_group_id: groupValue(props.defaultGroupId), side: props.defaultSide ?? NO_SIDE, received_date: props.defaultDate, notes: '' }
}

const schema = computed(() => z.object({
  full_name: z.string().trim().min(1, t('validation.required')).max(150, t('validation.max', { max: 150 })),
  // Empty is allowed (a draft); a typed amount must still be above zero.
  amount: z.string()
    .refine(value => value === '' || amountPattern(base.value).test(value), t('validation.money'))
    .refine(value => value === '' || /[1-9]/.test(value), t('validation.positive')),
  // The API checks that the group belongs to this wedding.
  guest_group_id: z.string(),
  // Only radio values can be picked; the API checks the code too.
  side: z.string(),
  received_date: z.string(),
  notes: z.string().max(5000, t('validation.max', { max: 5000 }))
}))

type Schema = z.output<typeof schema.value>

const form = useTemplateRef('form')
const nameField = useTemplateRef('nameField')
const submitting = ref(false)
/** Set by the "Save and add another" button just before it submits the form. */
let addAnother = false

const groupItems = computed(() => [
  ...props.groups.map(group => ({ value: String(group.id), label: groupName(group.name) })),
  { value: NO_GROUP, label: groupName(null) }
])

const sideItems = computed(() => SIDE_OPTIONS.map(side => ({ value: side, label: t(sideLabelKey(side)) })))

watch(open, (isOpen) => {
  if (!isOpen) {
    return
  }

  const envelope = props.envelope
  Object.assign(state, envelope
    ? {
        full_name: envelope.full_name,
        amount: envelope.amount?.amount ?? '',
        guest_group_id: groupValue(envelope.guest_group_id),
        side: envelope.side ?? NO_SIDE,
        received_date: envelope.received_date ?? '',
        notes: envelope.notes ?? ''
      }
    : blank())
})

function submitAndAddAnother(): void {
  addAnother = true
  form.value?.submit()
}

async function onSubmit(event: FormSubmitEvent<Schema>): Promise<void> {
  const keepOpen = addAnother && !props.envelope
  addAnother = false
  submitting.value = true
  const data = event.data
  const payload = {
    full_name: data.full_name,
    amount: data.amount || null,
    guest_group_id: data.guest_group_id === NO_GROUP ? null : Number(data.guest_group_id),
    side: data.side === NO_SIDE ? null : data.side,
    received_date: data.received_date || null,
    notes: data.notes || null
  }

  try {
    const { data: saved } = props.envelope
      ? await api.patch<ResourceResponse<GiftEnvelope>>(`/weddings/${props.weddingId}/gift-envelopes/${props.envelope.id}`, payload)
      : await api.post<ResourceResponse<GiftEnvelope>>(`/weddings/${props.weddingId}/gift-envelopes`, payload)

    emit('saved', saved)

    if (keepOpen) {
      Object.assign(state, { full_name: '', amount: '', notes: '' })
      form.value?.clear()
      await nextTick()
      nameField.value?.inputRef?.focus()
    } else {
      open.value = false
    }
  } catch (error) {
    if (error instanceof ApiValidationError) {
      form.value?.setErrors(toFormErrors(error))
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <UModal
    v-model:open="open"
    scrollable
    :title="envelope ? $t('giftEnvelopes.form.editTitle') : $t('giftEnvelopes.form.createTitle')"
  >
    <template #body>
      <UForm
        id="gift-envelope-form"
        ref="form"
        novalidate
        :schema="schema"
        :state="state"
        class="space-y-4"
        @submit="onSubmit"
      >
        <UFormField
          :label="$t('giftEnvelopes.fields.fullName')"
          name="full_name"
          required
        >
          <UInput
            ref="nameField"
            v-model="state.full_name"
            autocomplete="off"
            class="w-full"
          />
        </UFormField>

        <UFormField
          :label="$t('fields.amount')"
          :hint="$t('giftEnvelopes.form.amountHint', { currency: base })"
          :help="$t('giftEnvelopes.form.draftHelp')"
          name="amount"
        >
          <MoneyInput
            v-model="state.amount"
            :currency-editable="false"
          />
        </UFormField>

        <UFormField
          :label="$t('giftEnvelopes.fields.side')"
          name="side"
        >
          <URadioGroup
            v-model="state.side"
            :items="sideItems"
            orientation="horizontal"
            variant="card"
            :ui="{ fieldset: 'flex-wrap gap-2' }"
          />
        </UFormField>

        <div class="grid gap-4 sm:grid-cols-2">
          <UFormField
            :label="$t('giftEnvelopes.fields.group')"
            name="guest_group_id"
          >
            <template #hint>
              <ULink
                :to="`/weddings/${weddingId}/settings/guest-groups`"
                class="text-xs"
              >
                {{ $t('guestGroups.manage') }}
              </ULink>
            </template>
            <Select2Input
              v-model="state.guest_group_id"
              :items="groupItems"
              class="w-full"
            />
          </UFormField>

          <UFormField
            :label="$t('revenues.fields.receivedDate')"
            name="received_date"
          >
            <DateInput
              v-model="state.received_date"
              clearable
            />
          </UFormField>
        </div>

        <UFormField
          :label="$t('giftEnvelopes.fields.description')"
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
      <div class="flex w-full flex-wrap justify-end gap-2">
        <UButton
          icon="i-lucide-x"
          :label="$t('common.cancel')"
          color="neutral"
          variant="ghost"
          @click="open = false"
        />
        <UButton
          v-if="!envelope"
          icon="i-lucide-save-plus"
          :label="$t('giftEnvelopes.form.saveAndAdd')"
          color="neutral"
          variant="outline"
          :loading="submitting"
          @click="submitAndAddAnother"
        />
        <UButton
          type="submit"
          form="gift-envelope-form"
          icon="i-lucide-save"
          :label="$t('common.save')"
          :loading="submitting"
        />
      </div>
    </template>
  </UModal>
</template>
