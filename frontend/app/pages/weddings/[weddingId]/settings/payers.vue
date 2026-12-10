<script setup lang="ts">
import * as z from 'zod'
import type { FormSubmitEvent } from '@nuxt/ui'
import type { CollectionResponse, Payer, ResourceResponse } from '~/types/api'

/**
 * Who pays the expenses (e.g. the groom, the bride's mother). Payments reference a payer by
 * id, so the report groups by payer and a rename keeps every payment and report line. A payer
 * still used by payments cannot be deleted (409 payer_in_use, shown in the dialog).
 */
const { t } = useI18n()
const route = useRoute()
const api = useApi()
const alert = useAlert()

useHead({ title: () => t('settings.payers') })

const weddingId = computed(() => Number(route.params.weddingId))
const payers = ref<Payer[]>([])
const loading = ref(true)

async function load(): Promise<void> {
  loading.value = true

  try {
    payers.value = (await api.get<CollectionResponse<Payer>>(`/weddings/${weddingId.value}/payers`)).data
  } catch {
    // Toasted by useApi.
  } finally {
    loading.value = false
  }
}

watch(weddingId, load, { immediate: true })

// Create / rename
const formOpen = ref(false)
const editing = ref<Payer | null>(null)
const state = reactive({ name: '' })
const form = useTemplateRef('form')
const submitting = ref(false)

const schema = computed(() => z.object({
  name: z.string().trim().min(1, t('validation.required')).max(100, t('validation.max', { max: 100 }))
}))

function openForm(payer: Payer | null): void {
  editing.value = payer
  state.name = payer?.name ?? ''
  formOpen.value = true
}

async function onSubmit(event: FormSubmitEvent<z.output<typeof schema.value>>): Promise<void> {
  submitting.value = true
  const url = `/weddings/${weddingId.value}/payers`

  try {
    if (editing.value) {
      await api.put<ResourceResponse<Payer>>(`${url}/${editing.value.id}`, event.data)
    } else {
      await api.post<ResourceResponse<Payer>>(url, event.data)
    }

    formOpen.value = false
    await Promise.all([alert.success(t('payers.saved')), load()])
  } catch (error) {
    if (error instanceof ApiValidationError) {
      form.value?.setErrors(toFormErrors(error))
    }
  } finally {
    submitting.value = false
  }
}

async function askDelete(payer: Payer): Promise<void> {
  const deleted = await alert.confirmDestructive({
    title: t('payers.deleteTitle', { name: payer.name }),
    text: t('payers.deleteDescription'),
    confirmLabel: t('common.delete'),
    action: async () => {
      try {
        await api.delete(`/weddings/${weddingId.value}/payers/${payer.id}`, { expectedStatuses: DIALOG_ERROR_STATUSES })
      } catch (error) {
        // 409: payments still use it; explained in the dialog, which stays open.
        if (error instanceof ApiError && error.status === 409) {
          return t('payers.inUse', { name: payer.name })
        }

        throw error
      }
    }
  })

  if (deleted) {
    await Promise.all([alert.success(t('payers.deleted')), load()])
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="max-w-2xl text-sm text-muted">
        {{ $t('payers.description') }}
      </p>
      <UButton
        icon="i-lucide-plus"
        :label="$t('payers.add')"
        @click="openForm(null)"
      />
    </div>

    <USkeleton
      v-if="loading && !payers.length"
      class="h-32"
    />

    <UEmpty
      v-else-if="!payers.length"
      icon="i-lucide-users"
      :title="$t('payers.empty')"
      :description="$t('payers.emptyDescription')"
    />

    <UCard
      v-else
      :ui="{ body: 'p-0 sm:p-0' }"
    >
      <ul class="divide-y divide-default">
        <li
          v-for="(payer, index) in payers"
          :key="payer.id"
          class="flex items-center justify-between gap-3 px-4 py-3 sm:px-6"
        >
          <span
            class="w-6 shrink-0 text-end text-sm text-muted tabular-nums"
            :aria-label="$t('common.rowNumber')"
          >{{ index + 1 }}</span>
          <div class="min-w-0 flex-1">
            <p class="font-medium wrap-break-word text-highlighted">
              {{ payer.name }}
            </p>
            <p class="text-xs text-muted">
              {{ $t('payers.paymentsCount', { count: payer.payments_count ?? 0 }, payer.payments_count ?? 0) }}
            </p>
          </div>
          <div class="flex shrink-0 gap-1">
            <UButton
              icon="i-lucide-pencil"
              color="neutral"
              variant="ghost"
              :aria-label="$t('common.editItem', { name: payer.name })"
              @click="openForm(payer)"
            />
            <UButton
              icon="i-lucide-trash-2"
              color="error"
              variant="ghost"
              :aria-label="$t('common.deleteItem', { name: payer.name })"
              @click="askDelete(payer)"
            />
          </div>
        </li>
      </ul>
    </UCard>

    <UModal
      v-model:open="formOpen"
      :title="editing ? $t('payers.editTitle') : $t('payers.createTitle')"
    >
      <template #body>
        <UForm
          id="payer-form"
          ref="form"
          novalidate
          :schema="schema"
          :state="state"
          @submit="onSubmit"
        >
          <UFormField
            :label="$t('payers.name')"
            :help="editing ? $t('payers.renameHelp') : undefined"
            name="name"
            required
          >
            <UInput
              v-model="state.name"
              :placeholder="$t('payers.namePlaceholder')"
              :maxlength="100"
              autofocus
              class="w-full"
            />
          </UFormField>
        </UForm>
      </template>

      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton
            icon="i-lucide-x"
            :label="$t('common.cancel')"
            color="neutral"
            variant="ghost"
            @click="formOpen = false"
          />
          <UButton
            type="submit"
            form="payer-form"
            icon="i-lucide-save"
            :label="$t('common.save')"
            :loading="submitting"
          />
        </div>
      </template>
    </UModal>
  </div>
</template>
