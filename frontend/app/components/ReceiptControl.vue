<script setup lang="ts">
import type PhotoSwipe from 'photoswipe'
import type { ExpensePayment, ResourceResponse } from '~/types/api'

/**
 * Receipt of one payment: attach (with progress), open, replace, remove.
 *
 * Files are checked here first (type, 5 MB) so a wrong file fails at once instead of after
 * the upload; the API checks again by content. The file is fetched through a short-lived
 * signed URL: images open in a lightbox on this page, PDFs download (the API sends them as
 * attachments, never rendered on its origin).
 */
const props = defineProps<{
  weddingId: number
  expenseId: number
  payment: ExpensePayment
  /** Table rows: the file limits move into the attach button's tooltip. */
  compact?: boolean
}>()

const emit = defineEmits<{ changed: [] }>()

const TYPES = RECEIPT_TYPES

const { t } = useI18n()
const api = useApi()
const alert = useAlert()

const input = useTemplateRef('input')
const progress = ref<number | null>(null)
const error = ref<string | null>(null)
const opening = ref(false)
let lightbox: PhotoSwipe | null = null

const url = computed(() => receiptUrl(props.weddingId, props.expenseId, props.payment.id))
const isPdf = computed(() => props.payment.receipt?.mime_type === 'application/pdf')
const formatSize = formatFileSize

function choose(): void {
  error.value = null
  input.value?.click()
}

async function onFile(event: Event): Promise<void> {
  const element = event.target as HTMLInputElement
  const file = element.files?.[0]
  // Reset, so choosing the same file again still fires "change".
  element.value = ''

  if (!file) {
    return
  }

  const problem = receiptFileProblem(file)

  if (problem) {
    error.value = t(problem.key, problem)

    return
  }

  const body = new FormData()
  body.append('receipt', file)
  progress.value = 0

  try {
    await api.upload<ResourceResponse<ExpensePayment>>(url.value, body, (fraction) => {
      progress.value = Math.round(fraction * 100)
    })
    emit('changed')
    await alert.success(t('receipts.uploaded'))
  } catch (caught) {
    if (caught instanceof ApiValidationError) {
      error.value = caught.errors.receipt?.[0] ?? caught.message
    }
  } finally {
    progress.value = null
  }
}

/** Loads the image so PhotoSwipe gets its real size (it needs width and height up front). */
function loadImage(src: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const image = new Image()
    image.onload = () => resolve(image)
    image.onerror = () => reject(new Error('Receipt image failed to load'))
    image.src = src
  })
}

async function openReceipt(): Promise<void> {
  opening.value = true

  try {
    const { data } = await api.get<ResourceResponse<{ url: string, expires_at: string }>>(url.value)

    if (isPdf.value) {
      // Attachment response: the browser downloads it and stays on this page.
      const link = document.createElement('a')
      link.href = data.url
      link.rel = 'noopener'
      link.click()

      return
    }

    await showInLightbox(data.url)
  } catch (caught) {
    // API errors are toasted by useApi; only an image that fails to load is reported here.
    if (!(caught instanceof ApiError)) {
      error.value = t('receipts.loadFailed')
    }
  } finally {
    opening.value = false
  }
}

/**
 * Shows the image in a PhotoSwipe lightbox on this page (pinch / wheel zoom, Esc to close).
 * PhotoSwipe and its CSS are loaded on first use only. The signed URL lives 2 minutes, but
 * the image is fully loaded before the lightbox opens, so expiry does not matter after that.
 */
async function showInLightbox(src: string): Promise<void> {
  const [{ default: PhotoSwipe }, image] = await Promise.all([
    import('photoswipe'),
    loadImage(src),
    import('photoswipe/style.css')
  ])

  lightbox?.destroy()
  lightbox = new PhotoSwipe({
    dataSource: [{
      src,
      width: image.naturalWidth,
      height: image.naturalHeight,
      // Set as an attribute by PhotoSwipe, never as HTML.
      alt: props.payment.receipt?.original_name ?? ''
    }],
    showHideAnimationType: 'fade',
    bgOpacity: 0.9,
    closeTitle: t('receipts.lightbox.close'),
    zoomTitle: t('receipts.lightbox.zoom'),
    errorMsg: t('receipts.loadFailed')
  })
  lightbox.on('destroy', () => {
    lightbox = null
  })
  lightbox.init()
}

onBeforeUnmount(() => lightbox?.destroy())

async function askRemove(): Promise<void> {
  const removed = await alert.confirmDestructive({
    title: t('receipts.removeTitle'),
    text: props.payment.receipt?.original_name,
    confirmLabel: t('receipts.remove'),
    action: async () => {
      await api.delete(url.value, { expectedStatuses: DIALOG_ERROR_STATUSES })
    }
  })

  if (removed) {
    emit('changed')
    await alert.success(t('receipts.removed'))
  }
}
</script>

<template>
  <div class="space-y-1">
    <input
      ref="input"
      type="file"
      :accept="TYPES.join(',')"
      class="hidden"
      :aria-label="$t('receipts.choose')"
      data-testid="receipt-input"
      @change="onFile"
    >

    <div
      v-if="progress !== null"
      class="space-y-1"
    >
      <UProgress
        :model-value="progress"
        size="sm"
      />
      <p class="text-xs text-muted tabular-nums">
        {{ $t('receipts.uploading', { percent: progress }) }}
      </p>
    </div>

    <div
      v-else-if="payment.receipt"
      class="flex flex-wrap items-center gap-1"
    >
      <UButton
        :icon="isPdf ? 'i-lucide-download' : 'i-lucide-image'"
        :label="isPdf ? $t('receipts.download') : $t('receipts.open')"
        color="neutral"
        variant="soft"
        size="xs"
        :loading="opening"
        :title="`${payment.receipt.original_name} · ${formatSize(payment.receipt.size)}`"
        @click="openReceipt"
      />
      <UButton
        icon="i-lucide-replace"
        color="neutral"
        variant="ghost"
        size="xs"
        :aria-label="$t('receipts.replace')"
        @click="choose"
      />
      <UButton
        icon="i-lucide-trash-2"
        color="error"
        variant="ghost"
        size="xs"
        :aria-label="$t('receipts.remove')"
        @click="askRemove"
      />
    </div>

    <div v-else>
      <UButton
        icon="i-lucide-paperclip"
        :label="$t('receipts.attach')"
        color="neutral"
        variant="ghost"
        size="xs"
        :title="compact ? $t('receipts.limits') : undefined"
        @click="choose"
      />
      <p
        v-if="!compact"
        class="text-xs text-muted"
      >
        {{ $t('receipts.limits') }}
      </p>
    </div>

    <p
      v-if="error"
      class="text-xs text-error"
      role="alert"
    >
      {{ error }}
    </p>
  </div>
</template>
