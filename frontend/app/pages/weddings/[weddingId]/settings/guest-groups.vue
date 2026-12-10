<script setup lang="ts">
import * as z from 'zod'
import type { FormSubmitEvent } from '@nuxt/ui'
import type { CollectionResponse, GuestGroup, ResourceResponse } from '~/types/api'

/**
 * Who gave gift envelopes (e.g. the groom's family, colleagues). Envelopes reference a group
 * by id, so a rename keeps every envelope and report line. A group still used by envelopes,
 * deleted ones included, cannot be deleted (409 guest_group_in_use, shown in the dialog).
 */
const { t } = useI18n()
const route = useRoute()
const api = useApi()
const alert = useAlert()
const groupName = useGuestGroupName()

useHead({ title: () => t('settings.guestGroups') })

const weddingId = computed(() => Number(route.params.weddingId))
const groups = ref<GuestGroup[]>([])
const loading = ref(true)

async function load(): Promise<void> {
  loading.value = true

  try {
    groups.value = (await api.get<CollectionResponse<GuestGroup>>(`/weddings/${weddingId.value}/guest-groups`)).data
  } catch {
    // Toasted by useApi.
  } finally {
    loading.value = false
  }
}

watch(weddingId, load, { immediate: true })

// Create / rename
const formOpen = ref(false)
const editing = ref<GuestGroup | null>(null)
const state = reactive({ name: '' })
const form = useTemplateRef('form')
const submitting = ref(false)

const schema = computed(() => z.object({
  name: z.string().trim().min(1, t('validation.required')).max(100, t('validation.max', { max: 100 }))
}))

function openForm(group: GuestGroup | null): void {
  editing.value = group
  // A default group is edited under its shown (translated) name.
  state.name = group ? groupName(group.name) : ''
  formOpen.value = true
}

async function onSubmit(event: FormSubmitEvent<z.output<typeof schema.value>>): Promise<void> {
  submitting.value = true
  const url = `/weddings/${weddingId.value}/guest-groups`

  try {
    if (editing.value) {
      // Saved unchanged: keep the stored name, so a default group stays translated in every
      // language instead of being frozen in the current one.
      const unchanged = event.data.name === groupName(editing.value.name)
      await api.put<ResourceResponse<GuestGroup>>(`${url}/${editing.value.id}`, { name: unchanged ? editing.value.name : event.data.name })
    } else {
      await api.post<ResourceResponse<GuestGroup>>(url, event.data)
    }

    formOpen.value = false
    await Promise.all([alert.success(t('guestGroups.saved')), load()])
  } catch (error) {
    if (error instanceof ApiValidationError) {
      form.value?.setErrors(toFormErrors(error))
    }
  } finally {
    submitting.value = false
  }
}

async function askDelete(group: GuestGroup): Promise<void> {
  const name = groupName(group.name)
  const deleted = await alert.confirmDestructive({
    title: t('guestGroups.deleteTitle', { name }),
    text: t('guestGroups.deleteDescription'),
    confirmLabel: t('common.delete'),
    action: async () => {
      try {
        await api.delete(`/weddings/${weddingId.value}/guest-groups/${group.id}`, { expectedStatuses: DIALOG_ERROR_STATUSES })
      } catch (error) {
        // 409: envelopes still use it; explained in the dialog, which stays open.
        if (error instanceof ApiError && error.status === 409) {
          return t('guestGroups.inUse', { name })
        }

        throw error
      }
    }
  })

  if (deleted) {
    await Promise.all([alert.success(t('guestGroups.deleted')), load()])
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="max-w-2xl text-sm text-muted">
        {{ $t('guestGroups.description') }}
      </p>
      <UButton
        icon="i-lucide-plus"
        :label="$t('guestGroups.add')"
        @click="openForm(null)"
      />
    </div>

    <USkeleton
      v-if="loading && !groups.length"
      class="h-32"
    />

    <UEmpty
      v-else-if="!groups.length"
      icon="i-lucide-mail"
      :title="$t('guestGroups.empty')"
      :description="$t('guestGroups.emptyDescription')"
    />

    <UCard
      v-else
      :ui="{ body: 'p-0 sm:p-0' }"
    >
      <ul class="divide-y divide-default">
        <li
          v-for="(group, index) in groups"
          :key="group.id"
          class="flex items-center justify-between gap-3 px-4 py-3 sm:px-6"
        >
          <span
            class="w-6 shrink-0 text-end text-sm text-muted tabular-nums"
            :aria-label="$t('common.rowNumber')"
          >{{ index + 1 }}</span>
          <div class="min-w-0 flex-1">
            <p class="font-medium wrap-break-word text-highlighted">
              {{ groupName(group.name) }}
            </p>
            <p class="text-xs text-muted">
              {{ $t('guestGroups.envelopesCount', { count: group.envelopes_count ?? 0 }, group.envelopes_count ?? 0) }}
            </p>
          </div>
          <div class="flex shrink-0 gap-1">
            <UButton
              icon="i-lucide-pencil"
              color="neutral"
              variant="ghost"
              :aria-label="$t('common.editItem', { name: groupName(group.name) })"
              @click="openForm(group)"
            />
            <UButton
              icon="i-lucide-trash-2"
              color="error"
              variant="ghost"
              :aria-label="$t('common.deleteItem', { name: groupName(group.name) })"
              @click="askDelete(group)"
            />
          </div>
        </li>
      </ul>
    </UCard>

    <UModal
      v-model:open="formOpen"
      :title="editing ? $t('guestGroups.editTitle') : $t('guestGroups.createTitle')"
    >
      <template #body>
        <UForm
          id="guest-group-form"
          ref="form"
          novalidate
          :schema="schema"
          :state="state"
          @submit="onSubmit"
        >
          <UFormField
            :label="$t('guestGroups.name')"
            :help="editing ? $t('guestGroups.renameHelp') : undefined"
            name="name"
            required
          >
            <UInput
              v-model="state.name"
              :placeholder="$t('guestGroups.namePlaceholder')"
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
            form="guest-group-form"
            icon="i-lucide-save"
            :label="$t('common.save')"
            :loading="submitting"
          />
        </div>
      </template>
    </UModal>
  </div>
</template>
