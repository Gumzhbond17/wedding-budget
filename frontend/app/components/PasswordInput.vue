<script setup lang="ts">
/**
 * Password field with a show/hide button. Attributes such as autocomplete and class fall
 * through to the UInput, so it is used like a plain UInput without the type.
 */
const model = defineModel<string>({ default: '' })

const visible = ref(false)
</script>

<template>
  <!-- ms-reveal: Edge adds its own eye button to password fields, which would show up next to ours. -->
  <UInput
    v-model="model"
    :type="visible ? 'text' : 'password'"
    autocapitalize="none"
    spellcheck="false"
    :ui="{ base: '[&::-ms-reveal]:hidden', trailing: 'pe-1' }"
  >
    <template #trailing>
      <UButton
        :icon="visible ? 'i-lucide-eye-off' : 'i-lucide-eye'"
        color="neutral"
        variant="link"
        size="sm"
        :aria-label="visible ? $t('auth.fields.hidePassword') : $t('auth.fields.showPassword')"
        @click="visible = !visible"
      />
    </template>
  </UInput>
</template>
