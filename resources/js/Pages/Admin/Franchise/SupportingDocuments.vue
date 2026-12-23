<script setup>
import { inject, onBeforeUnmount, ref } from 'vue'
import http from '@/lib/http'
import DocumentPreview from '../Ownership/DocumentPreview.vue'

const props = defineProps({ franchiseReference: { type: String, required: true } })
const route = inject('route')
const data = ref(null)
const preview = ref(null)
const loading = ref(false)
const error = ref('')
let request

async function load() {
    request?.abort()
    const current = new AbortController()
    request = current
    loading.value = true
    error.value = ''
    try {
        const response = await http.get(route('transactions.documents.index', props.franchiseReference), { signal: current.signal })
        if (!current.signal.aborted) data.value = response.data
    } catch {
        if (!current.signal.aborted) error.value = 'Unable to load supporting documents.'
    } finally {
        if (!current.signal.aborted) loading.value = false
    }
}

function toggle(event) {
    if (event.target.open) load()
    else preview.value?.close()
}

function show(document) {
    preview.value?.show(props.franchiseReference, [document], document)
}

onBeforeUnmount(() => request?.abort())
</script>

<template>
    <details open class="rounded-2xl border border-slate-200 bg-white" @toggle="toggle">
        <summary class="cursor-pointer px-5 py-4 text-sm font-bold text-slate-900">Supporting documents</summary>
        <p v-if="loading" role="status" class="px-5 pb-4 text-sm text-slate-600">Loading supporting documents…</p>
        <p v-else-if="error" role="alert" class="px-5 pb-4 text-sm text-red-700">
            {{ error }} <button type="button" class="underline" @click="load">Retry</button>
        </p>
        <div v-else-if="data" class="space-y-4 border-t border-slate-100 p-5">
            <ul class="grid gap-x-5 divide-y divide-slate-100 sm:grid-cols-2">
                <li v-for="requirement in data.requirements" :key="requirement.key" class="flex items-center justify-between gap-3 py-2 text-sm">
                    <div class="min-w-0">
                        <p>{{ requirement.label }}</p>
                        <p v-if="data.saved[requirement.key]" class="break-words text-xs text-slate-500">
                            {{ data.saved[requirement.key].original_name }}
                        </p>
                    </div>
                    <button v-if="data.saved[requirement.key]" type="button" :aria-label="'Preview ' + requirement.label"
                        class="shrink-0 font-semibold text-brand-900 underline" @click="show(data.saved[requirement.key])">Preview</button>
                    <span v-else class="shrink-0 text-xs text-slate-500">No saved scan</span>
                </li>
            </ul>
            <DocumentPreview ref="preview" inline expandable />
        </div>
    </details>
</template>
