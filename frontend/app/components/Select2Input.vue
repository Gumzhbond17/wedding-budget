<script setup lang="ts">
import $ from 'jquery'
import select2 from 'select2'

/**
 * Select box backed by Select2, with a search field once the list is long. Used like a
 * USelect: v-model plus { value, label } items, inside or outside a UFormField.
 *
 * Inside a UModal the dropdown is attached to the dialog instead of <body>: the modal traps
 * focus and ignores pointers outside itself, so a dropdown in <body> could be neither typed
 * in nor clicked. Give that modal the `scrollable` prop, because a regular one clips its
 * content and would cut the dropdown off at the modal's edge.
 */
const props = defineProps<{
  items: { value: string, label: string }[]
  /** Accessible name; not needed inside a UFormField, whose label is used. */
  ariaLabel?: string
  disabled?: boolean
}>()

const model = defineModel<string>({ required: true })

/** Lists shorter than this show no search field: it would only be in the way. */
const MIN_ITEMS_FOR_SEARCH = 8

const { t } = useI18n()
const { id: fieldId, labelId, color, disabled, ariaAttrs, emitFormChange, emitFormBlur } = useFormField<{ disabled?: boolean }>(props)
const fallbackId = useId()
const id = computed(() => fieldId.value ?? fallbackId)

const element = useTemplateRef<HTMLSelectElement>('element')

function isReady(select: HTMLSelectElement | null): select is HTMLSelectElement {
  return select !== null && select.classList.contains('select2-hidden-accessible')
}

/** Pushes the model into the <select> and lets Select2 redraw it. */
function sync(): void {
  const select = element.value

  if (!isReady(select)) {
    return
  }

  select.value = model.value
  select.disabled = Boolean(disabled.value)
  // Namespaced, so only Select2 reacts and our own change handler below does not.
  $(select).trigger('change.select2')
}

/**
 * Select2 names its control after the selected value only. Put the field's name in front, as
 * a native select does ("Group, Friends"), and pass on the form field's error state.
 */
function label(): void {
  const select = element.value
  const control = isReady(select) ? select.parentElement?.querySelector('.select2-selection') : null
  const value = control?.querySelector('.select2-selection__rendered')

  if (!control || !value) {
    return
  }

  control.id = `${id.value}-control`

  if (props.ariaLabel) {
    control.setAttribute('aria-label', props.ariaLabel)
  }

  control.setAttribute('aria-labelledby', [props.ariaLabel ? control.id : labelId.value, value.id].filter(Boolean).join(' '))

  for (const [name, attribute] of Object.entries(ariaAttrs.value ?? {})) {
    control.setAttribute(name, String(attribute))
  }
}

onMounted(() => {
  const select = element.value!

  // As a CommonJS module Select2 exports an installer; pass our jQuery so both share one copy.
  if (!$.fn.select2) {
    (select2 as unknown as (root: Window, jQuery: JQueryStatic) => void)(window, $)
  }

  const dialog = select.closest<HTMLElement>('[role="dialog"]')

  $(select)
    .select2({
      width: '100%',
      minimumResultsForSearch: MIN_ITEMS_FOR_SEARCH,
      dropdownParent: $(dialog ?? document.body),
      // Functions, read each time they are shown, so they follow a language switch.
      language: {
        noResults: () => t('common.noMatches'),
        search: () => t('common.searchOptions')
      } as Select2.Options['language']
    })
    // Select2 raises jQuery events, which Vue's native listeners do not receive.
    .on('change', () => {
      model.value = select.value
      // UForm validates the parent's state, which is updated on the next tick.
      nextTick(emitFormChange)
    })
    /*
     * Select2 4.2.0 empties its search field on close but still remembers the last term, and
     * skips a search for a term equal to it: reopening and typing the same letter would show
     * the whole list. An input event on the empty field makes it forget.
     */
    .on('select2:open', () => {
      $('.select2-container--open .select2-search__field').trigger('input')
    })
    .on('select2:close', () => emitFormBlur())

  sync()
  label()
})

// After the DOM update, when the <option> elements already match the new items.
watch([model, () => props.items, disabled], sync, { flush: 'post' })
watch([() => props.ariaLabel, labelId, ariaAttrs], label, { flush: 'post' })

// Before unmount, while the <select> is still in the page: also removes an open dropdown.
onBeforeUnmount(() => {
  if (isReady(element.value)) {
    $(element.value).off().select2('destroy')
  }
})
</script>

<template>
  <!-- Select2 inserts its control next to the <select>; this wrapper keeps it out of the
       parent's child list, which Vue manages. -->
  <div
    data-slot="select2"
    :data-invalid="color === 'error' || undefined"
  >
    <select
      :id="id"
      ref="element"
    >
      <!-- The label is part of the key because Select2 caches each option's text on its
           element: a translated label needs a new element to be noticed. -->
      <option
        v-for="item in items"
        :key="`${item.value}:${item.label}`"
        :value="item.value"
      >
        {{ item.label }}
      </option>
    </select>
  </div>
</template>
