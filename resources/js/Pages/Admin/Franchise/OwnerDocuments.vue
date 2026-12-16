<script setup>
import { inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { Eye, Files, FileText } from 'lucide-vue-next'
import DocumentPreview from '../Ownership/DocumentPreview.vue'
import { formatOwnerName } from '@/lib/formatOwnerName'
import http from '@/lib/http'

const props = defineProps({
    ownership: { type: Object, required: true },
    defaultAttachmentId: { type: String, default: null },
})
const route = inject('route')
const preview = ref(null)
const attachments = ref(props.ownership.attachments ?? [])
const loading = ref(!props.ownership.attachments)
const errorMessage = ref('')
let request

async function load() {
    const current = new AbortController()
    request = current
    loading.value = true
    errorMessage.value = ''
    try {
        const { data } = await http.get(route('ownerships.show', props.ownership.id), { signal: current.signal })
        if (!current.signal.aborted) attachments.value = data.ownership.attachments
    } catch {
        if (!current.signal.aborted) errorMessage.value = 'Unable to load the attachments.'
    } finally {
        if (!current.signal.aborted) loading.value = false
    }
}

function openPreview(attachment = null) {
    preview.value.show(props.ownership.id, attachments.value, attachment)
}

onMounted(() => {
    if (!props.ownership.attachments) {
        load()
        return
    }

    const defaultAttachment = attachments.value.find(attachment => attachment.id === props.defaultAttachmentId)
    if (defaultAttachment) openPreview(defaultAttachment)
})
onBeforeUnmount(() => request?.abort())
</script>

<template>
    <div class="min-w-0 space-y-3 p-4 sm:p-5" :aria-busy="loading">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="min-w-0 break-words text-sm font-semibold text-slate-800">{{ formatOwnerName(ownership.owner) || 'Unknown owner' }}</h4>
            <button v-if="attachments.length > 1 && !loading" type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-brand-200 px-3 py-2 text-xs font-semibold text-brand-900 hover:bg-brand-50" @click="openPreview()">
                <Files aria-hidden="true" class="h-4 w-4" /> Preview all as PDF
            </button>
        </div>
        <p v-if="loading" role="status" class="text-sm text-slate-600">Loading attachments...</p>
        <p v-else-if="errorMessage" role="alert" class="text-sm text-red-700">{{ errorMessage }} <button type="button" class="font-semibold underline" @click="load">Retry</button></p>
        <ul v-else-if="attachments.length" class="max-h-56 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200 bg-white">
            <li v-for="attachment in attachments" :key="attachment.id" class="flex items-center gap-3 px-3 py-2.5">
                <span class="hidden rounded-lg bg-brand-50 p-2 text-brand-700 sm:block"><FileText aria-hidden="true" class="h-4 w-4" /></span>
                <div class="min-w-0 flex-1">
                    <p class="break-words text-sm font-medium text-slate-800">{{ attachment.document_name || attachment.original_name }}</p>
                    <p v-if="attachment.document_name && attachment.document_name !== attachment.original_name" class="break-all text-xs text-slate-500">{{ attachment.original_name }}</p>
                </div>
                <button type="button" :aria-label="`Preview ${attachment.document_name || attachment.original_name}`" class="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-brand-50 px-2.5 py-2 text-xs font-semibold text-brand-900 hover:bg-brand-100" @click="openPreview(attachment)">
                    <Eye aria-hidden="true" class="h-4 w-4" /> Preview
                </button>
            </li>
        </ul>
        <p v-else class="rounded-xl border border-dashed border-slate-200 bg-slate-50 p-4 text-sm text-slate-600">No attachments for this owner.</p>
        <DocumentPreview ref="preview" inline />
    </div>
</template>
