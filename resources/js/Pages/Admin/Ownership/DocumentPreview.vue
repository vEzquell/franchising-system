<script setup>
import { inject, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { Download, Loader2, Maximize2, X } from 'lucide-vue-next'
import http from '@/lib/http'

const props = defineProps({
    inline: { type: Boolean, default: false },
    downloadRoute: { type: String, default: 'ownerships.attachments.download' },
    combinedTitle: { type: String, default: 'Combined ownership documents' },
    combinedFilename: { type: String, default: 'ownership-documents.pdf' },
    expandable: { type: Boolean, default: false },
    fillHeight: { type: Boolean, default: false },
})
const emit = defineEmits(['visibility-change'])
const route = inject('route')
const titleId = useId()
const expandedTitleId = useId()
const dialog = ref(null)
const expandedDialog = ref(null)
const expanded = ref(false)
const active = ref(false)
watch(active, value => emit('visibility-change', value))
const url = ref('')
const errorMessage = ref('')
const loadingMessage = ref('')
const title = ref('')
const filename = ref('')
const mimeType = ref('')
let request

function close() {
    request?.abort()
    closeExpanded()
    if (!props.inline) dialog.value?.close()
    active.value = false
    if (url.value) URL.revokeObjectURL(url.value)
    url.value = ''
}

async function openExpanded() {
    if (!url.value || !expandedDialog.value || expanded.value) return

    expanded.value = true
    await nextTick()
    if (expanded.value) expandedDialog.value?.showModal()
}

function closeExpanded() {
    expandedDialog.value?.close()
    expanded.value = false
}

async function show(recordId, attachments, attachment = null) {
    if ((!props.inline && dialog.value.open) || !attachments.length) return

    close()
    const current = new AbortController()
    request = current
    errorMessage.value = ''
    loadingMessage.value = 'Loading attachment preview…'
    title.value = attachment ? attachment.document_name || attachment.original_name : props.combinedTitle
    filename.value = attachment ? attachment.original_name : props.combinedFilename
    mimeType.value = attachment ? attachment.mime_type : 'application/pdf'
    active.value = true
    if (!props.inline) dialog.value.showModal()

    try {
        let filesStarted = 0
        const readAttachment = async item => {
            if (!attachment && attachments.length > 1) {
                loadingMessage.value = `Loading attachment ${++filesStarted} of ${attachments.length}…`
            }

            if (item.file) return item.file.arrayBuffer()

            const { data } = await http.get(item.preview_url || route(props.downloadRoute, [recordId, item.id]), {
                responseType: 'arraybuffer',
                signal: current.signal,
                timeout: 30000,
            })
            return data
        }
        if (attachment && !['application/pdf', 'image/jpeg', 'image/png'].includes(attachment.mime_type)) {
            throw new Error('This attachment format cannot be previewed.')
        }
        let document
        if (attachment) {
            document = new Blob([await readAttachment(attachment)], { type: attachment.mime_type })
        } else if (attachments.length === 1 && attachments[0].mime_type === 'application/pdf') {
            document = new Blob([await readAttachment(attachments[0])], { type: 'application/pdf' })
        } else {
            const { combineOwnershipDocuments } = await import('./documents-pdf')
            document = await combineOwnershipDocuments(attachments, readAttachment, current.signal)
        }
        if (!current.signal.aborted) url.value = URL.createObjectURL(document)
    } catch (error) {
        if (!current.signal.aborted) {
            errorMessage.value = attachment && error.isAxiosError ? 'Unable to load this attachment.' : error.message || 'Unable to prepare the preview.'
        }
    }
}

function showFile(file, documentName) {
    close()
    errorMessage.value = ''
    title.value = documentName
    filename.value = file.name
    mimeType.value = file.type
    url.value = URL.createObjectURL(file)
    active.value = true
    if (!props.inline) dialog.value.showModal()
}

defineExpose({ show, showFile, close })
onBeforeUnmount(close)
</script>

<template>
    <Teleport to="body" :disabled="inline">
        <component
            :is="inline ? 'section' : 'dialog'"
            v-show="!inline || active"
            ref="dialog"
            :aria-labelledby="titleId"
            :class="inline ? ['rounded-xl border border-brand-100 bg-slate-50 p-3 sm:p-4', fillHeight && 'flex min-h-0 flex-1 flex-col'] : 'fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-5xl overflow-y-auto rounded-xl bg-white p-4 shadow-xl backdrop:bg-black/50 sm:p-5'"
            @cancel.prevent="close"
        >
            <div class="mb-3 flex shrink-0 items-center justify-between gap-3">
                <h2 :id="titleId" class="min-w-0 break-words font-bold text-brand-900">{{ title }}</h2>
                <button type="button" aria-label="Close attachment preview" class="shrink-0 rounded-lg p-2 hover:bg-brand-50" @click="close"><X class="h-5 w-5" /></button>
            </div>
            <template v-if="url">
                <div class="mb-3 flex shrink-0 flex-wrap gap-2">
                    <button v-if="expandable" type="button" class="admin-page-button gap-2" @click="openExpanded">
                        <Maximize2 aria-hidden="true" class="h-4 w-4" /> Enlarge
                    </button>
                    <a :href="url" :download="filename" class="inline-flex items-center gap-2 rounded-lg border border-brand-200 px-3 py-2 text-sm font-medium text-brand-900 hover:bg-brand-50">
                        <Download aria-hidden="true" class="h-4 w-4" /> {{ mimeType === 'application/pdf' ? 'Download PDF' : 'Download image' }}
                    </a>
                </div>
                <iframe v-if="mimeType === 'application/pdf'" :src="url" :title="title" class="w-full rounded-lg border border-brand-100 bg-white" :class="inline && fillHeight ? 'min-h-0 flex-1' : inline ? 'h-[min(60dvh,36rem)]' : 'h-[min(70dvh,52rem)]'"></iframe>
                <div v-else-if="inline && fillHeight" class="flex min-h-0 flex-1 items-center justify-center">
                    <img :src="url" :alt="title" class="max-h-full max-w-full object-contain" />
                </div>
                <img v-else :src="url" :alt="title" class="mx-auto max-w-full object-contain" :class="inline ? 'max-h-[60dvh]' : 'max-h-[70dvh]'" />
            </template>
            <p v-else-if="errorMessage" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ errorMessage }}</p>
            <p v-else role="status" class="flex items-center gap-2 rounded-lg bg-brand-50 p-3 text-sm text-brand-900">
                <Loader2 aria-hidden="true" class="size-4 shrink-0 motion-safe:animate-spin" /> {{ loadingMessage }}
            </p>
        </component>
    </Teleport>
    <Teleport v-if="expandable" to="body">
        <dialog ref="expandedDialog" :aria-labelledby="expandedTitleId" class="fixed inset-0 m-auto h-[calc(100dvh-1rem)] max-h-none w-[calc(100%-1rem)] max-w-none overflow-hidden rounded-xl bg-white p-0 shadow-xl backdrop:bg-black/60" @cancel.prevent="closeExpanded" @close="expanded = false">
            <div v-if="expanded && url" class="flex h-full flex-col">
                <div class="flex shrink-0 items-center justify-between gap-3 border-b border-brand-100 px-4 py-2">
                    <h2 :id="expandedTitleId" class="min-w-0 break-words font-semibold text-brand-900">{{ title }}</h2>
                    <button type="button" autofocus aria-label="Close enlarged preview" class="shrink-0 rounded-lg p-2 hover:bg-brand-50" @click="closeExpanded"><X aria-hidden="true" class="h-5 w-5" /></button>
                </div>
                <iframe v-if="mimeType === 'application/pdf'" :src="url" :title="title" class="w-full min-h-0 flex-1 bg-white"></iframe>
                <div v-else class="flex min-h-0 flex-1 items-center justify-center bg-slate-50 p-3">
                    <img :src="url" :alt="title" class="max-h-full max-w-full object-contain" />
                </div>
            </div>
        </dialog>
    </Teleport>
</template>
