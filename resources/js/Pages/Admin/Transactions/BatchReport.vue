<script setup>
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { Download, Eye, Layers, X } from 'lucide-vue-next'
import http from '@/lib/http'

const open = defineModel('open', { type: Boolean, default: false })
const props = defineProps({
    types: { type: Array, required: true },
    statuses: { type: Array, required: true },
    version: { type: Number, default: 0 },
    canSubmit: { type: Boolean, default: false },
})
const emit = defineEmits(['view'])
const route = inject('route')
const dialog = ref(null)
const type = ref('')
const batch = ref(1)
const lastBatch = ref(1)
const status = ref('')
const report = ref(null)
const loading = ref(false)
const submitting = ref(false)
const submitError = ref('')
const errorMessage = ref('')
const filters = computed(() => ({ type: type.value, batch: batch.value, status: status.value || undefined }))
let request

async function load() {
    request?.abort()
    report.value = null
    errorMessage.value = ''
    if (!open.value || !type.value) {
        loading.value = false
        return
    }

    const current = new AbortController()
    request = current
    loading.value = true
    try {
        const { data } = await http.get(route('transactions.report.index'), {
            params: filters.value,
            signal: current.signal,
        })
        if (!current.signal.aborted) {
            report.value = data.report
            lastBatch.value = data.report.last_page
        }
    } catch {
        if (!current.signal.aborted) errorMessage.value = 'Unable to load this transaction batch.'
    } finally {
        if (!current.signal.aborted) loading.value = false
    }
}

async function submitBatch() {
    if (!props.canSubmit || submitting.value || report.value?.batch_status !== 'open') return

    submitting.value = true
    submitError.value = ''
    try {
        await http.patch(route('transactions.report.submit'), {
            type: type.value,
            batch: batch.value,
            transaction_count: report.value.transaction_count,
        })
        await load()
    } catch (error) {
        if (error.response?.status === 422) await load()
        submitError.value = error.response?.data?.errors?.transaction_count?.[0] ?? 'Unable to submit this batch.'
    } finally {
        submitting.value = false
    }
}

function exportUrl(format) {
    return route('transactions.report.export', { format, ...filters.value })
}

function statusLabel(value) {
    return value.replaceAll('_', ' ')
}

watch(open, async visible => {
    await nextTick()
    if (!visible) {
        request?.abort()
        dialog.value.close()
        return
    }
    submitError.value = ''
    dialog.value.showModal()
    const initialType = props.types.find(option => option.workflow === 'renewal')?.value ?? props.types[0]?.value ?? ''
    if (!type.value && initialType) type.value = initialType
    else load()
})
watch(type, () => {
    batch.value = 1
    lastBatch.value = 1
})
watch([type, batch], () => { submitError.value = '' })
watch([type, batch, status, () => props.version], load)
onBeforeUnmount(() => request?.abort())
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" aria-labelledby="batch-report-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-6xl overflow-y-auto p-0" @cancel.prevent="open = false">
            <header class="admin-panel-header sticky top-0 z-10 flex items-center justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#E3F2FD] text-[#0D47A1]"><Layers aria-hidden="true" class="h-5 w-5" /></span>
                    <div>
                        <h2 id="batch-report-title" class="text-xl font-bold text-[#0D47A1]">Transaction batch report</h2>
                        <p class="mt-1 text-xs text-slate-500">Up to 50 transactions per batch, in filing order</p>
                    </div>
                </div>
                <button type="button" autofocus aria-label="Close batch report" class="rounded-xl p-2 text-slate-500 hover:bg-blue-50" @click="open = false"><X aria-hidden="true" class="h-5 w-5" /></button>
            </header>

            <div class="flex flex-wrap items-end justify-between gap-4 border-b border-blue-100 bg-slate-50/60 px-5 py-4 sm:px-6">
                <div class="flex min-w-0 flex-wrap items-end gap-3">
                    <label class="grid min-w-40 max-w-full gap-1 text-xs font-semibold text-slate-700 sm:max-w-xs">
                        Transaction type
                        <select v-model="type" :disabled="submitting" class="w-full min-w-0 rounded-xl border border-blue-200 bg-white px-3 py-2 text-sm font-normal">
                            <option value="" disabled>Select a type</option>
                            <option v-for="option in types" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-xs font-semibold text-slate-700">
                        Batch
                        <select v-model="batch" :disabled="!type || loading || submitting" class="rounded-xl border border-blue-200 bg-white px-3 py-2 text-sm font-normal disabled:opacity-50">
                            <option v-for="number in lastBatch" :key="number" :value="number">Batch {{ number }}</option>
                        </select>
                    </label>
                    <label class="grid min-w-32 gap-1 text-xs font-semibold text-slate-700">
                        Filing status
                        <select v-model="status" :disabled="submitting" class="rounded-xl border border-blue-200 bg-white px-3 py-2 text-sm font-normal capitalize">
                            <option value="">All statuses</option>
                            <option v-for="value in statuses" :key="value" :value="value">{{ statusLabel(value) }}</option>
                        </select>
                    </label>
                </div>
                <div v-if="report?.data.length" class="flex flex-wrap gap-2">
                    <a :href="exportUrl('xlsx')" class="admin-primary-button"><Download aria-hidden="true" class="h-4 w-4" /> Download Excel</a>
                    <a :href="exportUrl('pdf')" class="admin-page-button px-4 py-2.5 text-sm font-semibold"><Download aria-hidden="true" class="h-4 w-4" /> Download PDF</a>
                </div>
            </div>

            <p v-if="loading" role="status" class="p-6 text-sm text-slate-500">Loading transactions...</p>
            <p v-else-if="errorMessage" role="alert" class="p-6 text-sm text-red-700">{{ errorMessage }} <button type="button" class="font-semibold underline" @click="load()">Retry</button></p>
            <p v-else-if="!type" class="p-6 text-sm text-slate-500">Select a transaction type.</p>
            <template v-else-if="report">
                <div v-if="report.batch_status" class="flex flex-wrap items-center justify-between gap-3 border-b border-blue-100 px-5 py-3 text-sm sm:px-6">
                    <div>
                        <p class="font-semibold text-slate-800">Batch {{ report.current_page }} · {{ report.batch_status === 'submitted' ? 'Submitted' : 'Open' }}</p>
                        <p v-if="report.submitted_at" class="text-slate-600">{{ new Date(report.submitted_at).toLocaleString() }}<span v-if="report.submitted_by"> · {{ report.submitted_by }}</span></p>
                        <p v-if="submitError" role="alert" class="mt-1 text-red-700">{{ submitError }}</p>
                    </div>
                    <button v-if="canSubmit && report.batch_status === 'open' && report.transaction_count" type="button" class="admin-primary-button" :disabled="submitting" @click="submitBatch">
                        {{ submitting ? 'Submitting…' : `Submit batch (${report.transaction_count} transactions)` }}
                    </button>
                </div>
                <div class="max-h-[55dvh] overflow-auto">
                    <table class="w-full min-w-[880px] text-left text-sm">
                        <thead class="admin-table-head sticky top-0 bg-[#E3F2FD]">
                            <tr>
                                <th v-for="heading in ['No.', 'Name', 'SC No.', 'TTFO No.', 'Plate No.', 'MV File No.', 'Remarks', 'View']" :key="heading" scope="col" class="px-4 py-3">{{ heading }}</th>
                            </tr>
                        </thead>
                        <tbody class="admin-table-body">
                            <tr v-for="(row, index) in report.data" :key="row.id">
                                <td class="px-4 py-3 text-slate-500">{{ index + 1 }}</td>
                                <td class="px-4 py-3 font-medium">{{ row.name || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 font-mono font-semibold">{{ row.sc_number || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ row.ttfo_number || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ row.plate_number || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ row.mv_file_number || '—' }}</td>
                                <td class="max-w-64 whitespace-pre-line break-words px-4 py-3">{{ row.remarks || '—' }}</td>
                                <td class="px-4 py-3"><button type="button" :aria-label="`View transaction for ${row.sc_number}`" class="admin-page-button" @click="emit('view', row.id)"><Eye aria-hidden="true" class="h-4 w-4" /></button></td>
                            </tr>
                            <tr v-if="!report.data.length"><td colspan="8" class="p-8 text-center text-slate-500">No matching transactions in this batch.</td></tr>
                        </tbody>
                    </table>
                </div>
                <footer class="admin-pagination">
                    <p>{{ report.data.length }} {{ report.data.length === 1 ? 'transaction' : 'transactions' }} in batch {{ report.current_page }}</p>
                    <nav v-if="report.last_page > 1" aria-label="Batch navigation">
                        <button type="button" :disabled="submitting || !report.prev_page_url" class="admin-page-button" @click="batch = report.current_page - 1">Prev</button>
                        <span class="admin-page-number">Batch {{ report.current_page }} of {{ report.last_page }}</span>
                        <button type="button" :disabled="submitting || !report.next_page_url" class="admin-page-button" @click="batch = report.current_page + 1">Next</button>
                    </nav>
                </footer>
            </template>
        </dialog>
    </Teleport>
</template>
