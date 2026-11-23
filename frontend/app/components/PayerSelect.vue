<script setup lang="ts">
import type { Payer, ResourceResponse } from '~/types/api'

/**
 * Picks who paid from the wedding's payer list (Settings), by id. A name that is not in the
 * list can be added right here ("Add …"), so entering an expense never needs a detour to
 * Settings; the new payer is created through the API and selected. NO_PAYER = not recorded.
 */
const props = defineProps<{
  weddingId: number
  payers: Payer[]
  disabled?: boolean
}>()

/** Payer id as a string, or NO_PAYER. */
const model = defineModel<string>({ required: true })

const { t } = useI18n()
const api = useApi()

/** Payers created here, until the parent reloads its list. */
const created = ref<Payer[]>([])
const creating = ref(false)

const items = computed(() => {
  const all = [...props.payers, ...created.value.filter(payer => !props.payers.some(known => known.id === payer.id))]

  return [
    { value: NO_PAYER, label: t('payers.none') },
    ...all.map(payer => ({ value: String(payer.id), label: payer.name }))
  ]
})

async function create(name: string): Promise<void> {
  const trimmed = name.trim()

  if (!trimmed) {
    return
  }

  creating.value = true

  try {
    const { data } = await api.post<ResourceResponse<Payer>>(`/weddings/${props.weddingId}/payers`, { name: trimmed })
    created.value.push(data)
    model.value = String(data.id)
  } catch {
    // Toasted by useApi (e.g. the name already exists).
  } finally {
    creating.value = false
  }
}
</script>

<template>
  <USelectMenu
    v-model="model"
    :items="items"
    value-key="value"
    create-item
    :loading="creating"
    :disabled="disabled"
    :placeholder="t('payers.none')"
    icon="i-lucide-user"
    class="w-full"
    @create="create"
  />
</template>
