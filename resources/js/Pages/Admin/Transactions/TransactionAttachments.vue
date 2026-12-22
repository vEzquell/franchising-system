<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { Download, Eye, Files, ScanLine } from 'lucide-vue-next'
import DocumentPreview from '../Ownership/DocumentPreview.vue'
import ScannerCapture from './ScannerCapture.vue'
import Attachments from './Attachments.vue'
import { preferredAttachment } from './attachmentPreview'

const props = defineProps({
    transactionId: { type: String, required: true },
    attachments: { type: Array, required: true },
    requirements: { type: Array, default: () => [] },
    additionLimits: Object,
    additionErrors: Object,
    flaggedAttachments: { type: Array, default: () => [] },
    selectingCorrections: Boolean,
    canResubmit: Boolean,
    saving: Boolean,
})
const flagged = defineModel('flagged', { type: Array, default: () => [] })
const replacements = defineModel('replacements', { type: Object, default: () => ({}) })
const additions = defineModel('additions', { type: Array, default: () => [] })
const scanOpen = ref(false)
const scanAttachment = ref(null)
const scanError = ref('')
const route = inject('route')
const preview = ref(null)
const previewVisible = ref(false)
const downloadRoute = 'transactions.attachments.download'
const missingRequirements = computed(() => {
    const attached = new Set(props.attachments.map(attachment => attachment.document_key))
    return props.requirements.filter(requirement => !attached.has(requirement.key))
})

function attachmentLabel(attachment) {
    return attachment.document_name || attachment.original_name
}

function showPreview(attachment = null) {
    preview.value?.show(props.transactionId, props.attachments, attachment)
}

function startScan(attachment) {
    scanAttachment.value = attachment
    scanError.value = ''
    scanOpen.value = true
}

function addScan([file]) {
    if (file.size > 5 * 1024 * 1024) {
        scanError.value = 'Each attachment must be no larger than 5 MB.'
        return
    }

    replacements.value = { ...replacements.value, [scanAttachment.value.id]: file }
    scanOpen.value = false
}

function addUpload(event, attachment) {
    const [file] = event.target.files
    if (file) replacements.value = { ...replacements.value, [attachment.id]: file }
    event.target.value = ''
}

onMounted(() => {
    const first = preferredAttachment(props.attachments, attachment => attachment.document_key)
    if (first) showPreview(first)
})
</script>

<template>
    <div class="grid gap-6 px-5 py-5 text-sm sm:px-6" :class="attachments.length ? 'md:min-h-0 md:flex-1 md:grid-cols-[minmax(16rem,1fr)_minmax(0,1.7fr)] md:grid-rows-[minmax(0,1fr)]' : 'max-w-xl'">
        <div class="min-h-0 min-w-0 space-y-4" :class="attachments.length && 'md:overflow-y-auto md:overscroll-y-contain md:pr-2 md:[scrollbar-gutter:stable]'">
            <slot />
            <section aria-labelledby="transaction-attachments-title" class="min-w-0 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="transaction-attachments-title" class="font-semibold text-slate-800">Attachments</h3>
                    <button v-if="attachments.length" type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-brand-200 px-3 py-2 text-sm font-medium text-brand-900 hover:bg-brand-50" @click="showPreview()">
                        <Files aria-hidden="true" class="h-4 w-4" /> Preview all
                    </button>
                </div>
                <p v-if="!attachments.length && !missingRequirements.length && !canResubmit" class="rounded-xl border border-dashed border-slate-200 p-4 text-slate-600">No attachments.</p>
                <ul v-if="attachments.length" aria-label="Transaction documents" class="max-h-44 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200 bg-white md:max-h-none md:overflow-hidden">
                    <li v-for="attachment in attachments" :key="attachment.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                        :class="{ 'bg-red-50': flaggedAttachments.includes(attachment.id) || (selectingCorrections && flagged.includes(attachment.id)) }">
                        <div class="min-w-0">
                            <label v-if="selectingCorrections" class="flex items-start gap-2 break-words font-medium text-slate-800">
                                <input v-model="flagged" type="checkbox" :value="attachment.id" :disabled="saving" class="mt-0.5 rounded border-red-300 text-red-700 focus:ring-red-500" />
                                <span>{{ attachmentLabel(attachment) }}<span class="sr-only"> needs rescanning</span></span>
                            </label>
                            <p v-else class="break-words font-medium text-slate-800">{{ attachmentLabel(attachment) }}</p>
                            <p v-if="attachment.reuses_saved_file" class="mt-0.5 text-xs text-slate-600">Reused saved scan</p>
                            <p v-if="flaggedAttachments.includes(attachment.id)" class="mt-0.5 text-xs font-semibold text-red-800">Rescan requested</p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button type="button" :aria-label="`View ${attachmentLabel(attachment)}`" class="inline-flex items-center gap-1.5 rounded-lg bg-brand-50 px-2.5 py-1.5 font-medium text-brand-900 hover:bg-brand-100" @click="showPreview(attachment)">
                                <Eye aria-hidden="true" class="h-4 w-4" /> View
                            </button>
                            <a :href="route(downloadRoute, [transactionId, attachment.id])" :aria-label="`Download ${attachmentLabel(attachment)}`" class="rounded-lg p-1.5 text-brand-900 hover:bg-brand-50">
                                <Download aria-hidden="true" class="h-4 w-4" />
                            </a>
                        </div>
                        <div v-if="canResubmit && flaggedAttachments.includes(attachment.id)" class="flex w-full flex-wrap items-center gap-2">
                            <button type="button" :disabled="saving" class="admin-page-button" @click="startScan(attachment)">
                                <ScanLine aria-hidden="true" class="h-4 w-4" /> Rescan
                            </button>
                            <label class="admin-page-button cursor-pointer focus-within:ring-2 focus-within:ring-brand-600">
                                Upload replacement
                                <input type="file" accept="application/pdf,image/jpeg,image/png" class="sr-only" :disabled="saving"
                                    :aria-label="`Upload replacement for ${attachmentLabel(attachment)}`" @change="addUpload($event, attachment)" />
                            </label>
                            <p v-if="replacements[attachment.id]" role="status" class="w-full break-words text-xs font-medium text-green-800">Replacement ready · {{ replacements[attachment.id].name }}</p>
                        </div>
                    </li>
                </ul>
                <fieldset v-if="canResubmit" :disabled="saving">
                    <Attachments v-model="additions" correction :requirements="missingRequirements" :errors="additionErrors"
                        :max-name-length="191" :max-files="additionLimits.files" :max-total-megabytes="additionLimits.totalMegabytes" />
                </fieldset>
                <ul v-else-if="missingRequirements.length" aria-label="Missing documents" class="max-h-44 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200 bg-white">
                    <li v-for="requirement in missingRequirements" :key="requirement.key" class="flex flex-wrap justify-between gap-2 px-3 py-2">
                        <span class="break-words font-medium text-slate-800">{{ requirement.label }}</span>
                        <span class="text-xs text-slate-600">No file attached</span>
                    </li>
                </ul>
            </section>
        </div>
        <section v-if="attachments.length" aria-label="Attachment preview" class="flex min-h-0 min-w-0 flex-col" :class="previewVisible && 'h-[calc(100dvh-4rem)] md:h-auto'">
            <DocumentPreview ref="preview" inline expandable fill-height :download-route="downloadRoute" combined-title="All attachments" combined-filename="transaction-attachments.pdf" @visibility-change="previewVisible = $event" />
        </section>
        <ScannerCapture v-if="canResubmit" v-model:open="scanOpen" :remaining="1" :queue-error="scanError"
            :document-name="scanAttachment ? attachmentLabel(scanAttachment) : ''" @scanned="addScan" />
    </div>
</template>
