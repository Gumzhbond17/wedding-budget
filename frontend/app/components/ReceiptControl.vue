<script setup lang="ts">
import type PhotoSwipe from 'photoswipe'
import type { ExpensePayment, Receipt, ResourceResponse } from '~/types/api'

/**
 * Receipt files of one payment (up to RECEIPT_MAX_FILES): add several at once (with progress),
 * view the images one at a time in a gallery, download PDFs, remove single files.
 *
 * Files are checked here first (type, 5 MB, count) so a wrong file fails at once instead of after
 * the upload; the API checks again by content. Each file is fetched through its own short-lived
 * signed URL: images open in a PhotoSwipe gallery on this page (swipe / arrow keys to move between
 * them), PDFs download (the API sends them as attachments, never rendered on its origin).
 */
const props = defineProps<{
  weddingId: number
  expenseId: number
  payment: ExpensePayment
  /** Table rows: the file list moves into a popover, the limits into a tooltip. */
  compact?: boolean
}>()

const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const api = useApi()
const alert = useAlert()

const input = useTemplateRef('input')
const progress = ref<number | null>(null)
const error = ref<string | null>(null)
const opening = ref(false)
let lightbox: PhotoSwipe | null = null

const receipts = computed(() => props.payment.receipts ?? [])
const images = computed(() => receipts.value.filter(receipt => !isPdfReceipt(receipt)))
const pdfs = computed(() => receipts.value.filter(isPdfReceipt))
const canAdd = computed(() => receipts.value.length < RECEIPT_MAX_FILES)
const accept = RECEIPT_TYPES.join(',')

function fileUrl(receipt: Receipt): string {
  return receiptUrl(props.weddingId, props.expenseId, props.payment.id, receipt.id)
}

function describe(receipt: Receipt): string {
  return `${receipt.original_name} · ${formatFileSize(receipt.size)}`
}

function choose(): void {
  error.value = null
  input.value?.click()
}

/**
 * One request per file, one after the other: each file gets its own validation answer, and a
 * failed file stops the rest so the user sees which one it was.
 */
async function onFiles(event: Event): Promise<void> {
  const element = event.target as HTMLInputElement
  const files = Array.from(element.files ?? [])
  // Reset, so choosing the same files again still fires "change".
  element.value = ''

  if (files.length === 0) {
    return
  }

  const problem = receiptFilesProblem(files, receipts.value.length)

  if (problem) {
    error.value = t(problem.key, problem)

    return
  }

  let uploaded = 0
  progress.value = 0

  try {
    for (const file of files) {
      const body = new FormData()
      body.append('receipt', file)
      await api.upload<ResourceResponse<ExpensePayment>>(receiptsUrl(props.weddingId, props.expenseId, props.payment.id), body, (fraction) => {
        progress.value = Math.round(((uploaded + fraction) / files.length) * 100)
      })
      uploaded++
    }

    await alert.success(t('receipts.uploaded', { count: uploaded }))
  } catch (caught) {
    if (caught instanceof ApiValidationError) {
      error.value = caught.errors.receipt?.[0] ?? caught.message
    }
  } finally {
    progress.value = null

    if (uploaded > 0) {
      emit('changed')
    }
  }
}

async function signedUrl(receipt: Receipt): Promise<string> {
  const { data } = await api.get<ResourceResponse<{ url: string, expires_at: string }>>(fileUrl(receipt))

  return data.url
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

async function download(receipt: Receipt): Promise<void> {
  try {
    // Attachment response: the browser downloads it and stays on this page.
    const link = document.createElement('a')
    link.href = await signedUrl(receipt)
    link.rel = 'noopener'
    link.click()
  } catch {
    // API errors are toasted by useApi.
  }
}

/**
 * Shows the payment's images in a PhotoSwipe gallery, one at a time, starting at `start`
 * (pinch / wheel zoom, swipe or arrow keys between images, Esc to close). PhotoSwipe and its CSS
 * are loaded on first use only.
 *
 * Signed URLs live 2 minutes, so every image is fetched and fully loaded before the gallery
 * opens (at most RECEIPT_MAX_FILES small requests); expiry does not matter after that.
 */
async function openGallery(start = 0): Promise<void> {
  if (images.value.length === 0) {
    return
  }

  opening.value = true
  error.value = null

  try {
    const [{ default: PhotoSwipe }, slides] = await Promise.all([
      import('photoswipe'),
      Promise.all(images.value.map(async (receipt) => {
        const src = await signedUrl(receipt)
        const image = await loadImage(src)

        // alt is set as an attribute by PhotoSwipe, never as HTML.
        return { src, width: image.naturalWidth, height: image.naturalHeight, alt: receipt.original_name }
      })),
      import('photoswipe/style.css')
    ])

    lightbox?.destroy()
    lightbox = new PhotoSwipe({
      dataSource: slides,
      index: Math.min(start, slides.length - 1),
      loop: false,
      showHideAnimationType: 'fade',
      bgOpacity: 0.9,
      closeTitle: t('receipts.lightbox.close'),
      zoomTitle: t('receipts.lightbox.zoom'),
      arrowPrevTitle: t('receipts.lightbox.previous'),
      arrowNextTitle: t('receipts.lightbox.next'),
      indexIndicatorSep: ' / ',
      errorMsg: t('receipts.loadFailed')
    })
    lightbox.on('destroy', () => {
      lightbox = null
    })
    lightbox.init()
  } catch (caught) {
    // API errors are toasted by useApi; only an image that fails to load is reported here.
    if (!(caught instanceof ApiError)) {
      error.value = t('receipts.loadFailed')
    }
  } finally {
    opening.value = false
  }
}

function open(receipt: Receipt): Promise<void> {
  return isPdfReceipt(receipt) ? download(receipt) : openGallery(images.value.indexOf(receipt))
}

onBeforeUnmount(() => lightbox?.destroy())

async function askRemove(receipt: Receipt): Promise<void> {
  const removed = await alert.confirmDestructive({
    title: t('receipts.removeTitle'),
    text: receipt.original_name,
    confirmLabel: t('receipts.remove'),
    action: async () => {
      await api.delete(fileUrl(receipt), { expectedStatuses: DIALOG_ERROR_STATUSES })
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
      multiple
      :accept="accept"
      class="hidden"
      :aria-label="$t('receipts.choose')"
      data-testid="receipt-input"
      @change="onFiles"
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

    <template v-else-if="receipts.length > 0">
      <div class="flex flex-wrap items-center gap-1">
        <UButton
          v-if="images.length > 0"
          icon="i-lucide-images"
          :label="images.length > 1 ? $t('receipts.openCount', { count: images.length }) : $t('receipts.open')"
          color="neutral"
          variant="soft"
          size="xs"
          :loading="opening"
          @click="openGallery()"
        />
        <!-- Compact rows: PDFs as icon buttons; the full view lists them below. -->
        <template v-if="compact">
          <UButton
            v-for="pdf in pdfs"
            :key="pdf.id"
            icon="i-lucide-file-down"
            color="neutral"
            variant="soft"
            size="xs"
            :title="describe(pdf)"
            :aria-label="`${$t('receipts.download')}: ${pdf.original_name}`"
            @click="download(pdf)"
          />
        </template>
        <UButton
          v-if="canAdd"
          icon="i-lucide-paperclip"
          color="neutral"
          variant="ghost"
          size="xs"
          :title="$t('receipts.addMore', { remaining: RECEIPT_MAX_FILES - receipts.length })"
          :aria-label="$t('receipts.addMore', { remaining: RECEIPT_MAX_FILES - receipts.length })"
          @click="choose"
        />

        <UPopover v-if="compact">
          <UButton
            icon="i-lucide-trash-2"
            color="error"
            variant="ghost"
            size="xs"
            :aria-label="$t('receipts.manage')"
          />
          <template #content>
            <ReceiptFileList
              :receipts="receipts"
              class="w-72 p-2"
              @open="open"
              @remove="askRemove"
            />
          </template>
        </UPopover>
      </div>

      <ReceiptFileList
        v-if="!compact"
        :receipts="receipts"
        @open="open"
        @remove="askRemove"
      />
    </template>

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
