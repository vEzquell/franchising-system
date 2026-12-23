<script setup>
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { ArrowLeft, ChevronLeft, ChevronRight, Download, Eye, Layers, X } from 'lucide-vue-next'
import http from '@/lib/http'

const open = defineModel('open', { type: Boolean, default: false })
const props = defineProps({
    types: { type: Array, required: true },
    statuses: { type: Array, required: true },
    version: { type: Number, default: 0 },
    canSubmit: { type: Boolean, default: false },
})
const emit = defineEmits(['view', 'endorsed'])
const route = inject('route')
const dialog = ref(null)
const tableViewport = ref(null)
const type = ref('')
const batch = ref(1)
const lastBatch = ref(1)
const status = ref('')
const report = ref(null)
const page = ref(1)
const rowsPerPage = 10
const rowCount = computed(() => report.value?.data.length ?? 0)
const pageCount = computed(() => Math.max(1, Math.ceil(rowCount.value / rowsPerPage)))
const pageOffset = computed(() => (page.value - 1) * rowsPerPage)
const visibleRows = computed(() => report.value?.data.slice(pageOffset.value, pageOffset.value + rowsPerPage) ?? [])
const previewExcel = ref(false)
const loading = ref(false)
const batchAction = ref('')
const canShowEndorsement = computed(() => props.canSubmit && report.value?.transaction_count > 0 && !report.value.endorsed_at)
const canSubmitBatch = computed(() => props.canSubmit
    && ['open', 'endorsed'].includes(report.value?.batch_status)
    && report.value.transaction_count > 0)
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
            page.value = Math.min(page.value, pageCount.value)
        }
    } catch {
        if (!current.signal.aborted) errorMessage.value = 'Unable to load this transaction batch.'
    } finally {
        if (!current.signal.aborted) loading.value = false
    }
}

async function updateBatch(action) {
    const endorsing = action === 'endorse'
    const allowed = endorsing ? canShowEndorsement.value && report.value.can_endorse : canSubmitBatch.value
    if (!allowed || batchAction.value) return

    batchAction.value = action
    submitError.value = ''
    try {
        const { data } = await http.patch(route(`transactions.report.${action}`), {
            type: type.value,
            batch: batch.value,
            transaction_count: report.value.transaction_count,
        })
        if (endorsing) {
            status.value = ''
            emit('endorsed', data.message)
        } else {
            await load()
        }
    } catch (error) {
        if (error.response?.status === 422) await load()
        submitError.value = error.response?.data?.errors?.transaction_count?.[0] ?? `Unable to ${action} this batch.`
    } finally {
        batchAction.value = ''
    }
}

const excelDownloadUrl = computed(() => route('transactions.report.export', { format: 'xlsx', ...filters.value }))
const workbookDownloadUrl = computed(() => route('transactions.report.workbook', { status: status.value || undefined }))
const pdfPreviewUrl = computed(() => route('transactions.report.export', { format: 'pdf', ...filters.value, preview: 1 }))

function statusLabel(value) {
    return value.replaceAll('_', ' ')
}

watch(open, async visible => {
    await nextTick()
    if (!visible) {
        request?.abort()
        page.value = 1
        previewExcel.value = false
        dialog.value.close()
        return
    }
    submitError.value = ''
    dialog.value.showModal()
    const initialType = props.types.find(option => option.value === 'renewal')?.value ?? props.types[0]?.value ?? ''
    if (!type.value && initialType) type.value = initialType
    else load()
})
watch(type, () => {
    batch.value = 1
    lastBatch.value = 1
})
watch([type, batch], () => { submitError.value = '' })
watch([type, batch, status], () => { page.value = 1 })
watch([type, batch, status, () => props.version], load)
watch(page, () => {
    if (tableViewport.value) tableViewport.value.scrollTop = 0
})
onBeforeUnmount(() => request?.abort())
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" aria-labelledby="batch-report-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-6xl overflow-y-auto p-0" @cancel.prevent="open = false">
            <header class="admin-panel-header sticky top-0 z-10 flex items-center justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-100 text-brand-900"><Layers aria-hidden="true" class="h-5 w-5" /></span>
                    <div>
                        <h2 id="batch-report-title" class="text-xl font-bold text-brand-900">{{ previewExcel ? 'Excel preview' : 'Transaction batch report' }}</h2>
                        <p class="mt-1 text-xs text-slate-500">Up to 100 transactions per batch, in filing order</p>
                    </div>
                </div>
                <button type="button" autofocus aria-label="Close batch report" class="rounded-xl p-2 text-slate-500 hover:bg-brand-50" @click="open = false"><X aria-hidden="true" class="h-5 w-5" /></button>
            </header>

            <div class="flex flex-wrap items-end justify-between gap-4 border-b border-brand-100 bg-slate-50/60 px-5 py-4 sm:px-6">
                <div class="flex min-w-0 flex-wrap items-end gap-3">
                    <label class="grid min-w-40 max-w-full gap-1 text-xs font-semibold text-slate-700 sm:max-w-xs">
                        Transaction type
                        <select v-model="type" :disabled="Boolean(batchAction)" class="w-full min-w-0 rounded-xl border border-brand-200 bg-white px-3 py-2 text-sm font-normal">
                            <option value="" disabled>Select a type</option>
                            <option v-for="option in types" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-xs font-semibold text-slate-700">
                        Batch
                        <select v-model="batch" :disabled="!type || loading || Boolean(batchAction)" class="rounded-xl border border-brand-200 bg-white px-3 py-2 text-sm font-normal disabled:opacity-50">
                            <option v-for="number in lastBatch" :key="number" :value="number">Batch {{ number }}</option>
                        </select>
                    </label>
                    <label class="grid min-w-32 gap-1 text-xs font-semibold text-slate-700">
                        Filing status
                        <select v-model="status" :disabled="Boolean(batchAction)" class="rounded-xl border border-brand-200 bg-white px-3 py-2 text-sm font-normal capitalize">
                            <option value="">All statuses</option>
                            <option v-for="value in statuses" :key="value" :value="value">{{ statusLabel(value) }}</option>
                        </select>
                    </label>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button v-if="previewExcel || report?.data.length" type="button" class="admin-primary-button" :disabled="Boolean(batchAction)" @click="previewExcel = !previewExcel">
                        <ArrowLeft v-if="previewExcel" aria-hidden="true" class="h-4 w-4" />
                        <Eye v-else aria-hidden="true" class="h-4 w-4" />
                        {{ previewExcel ? 'Back to batch report' : 'Preview Excel' }}
                    </button>
                    <a v-if="previewExcel && report?.data.length" :href="excelDownloadUrl" class="admin-page-button px-4 py-2.5 text-sm font-semibold"><Download aria-hidden="true" class="h-4 w-4" /> {{ report.endorsed_at ? 'Download final Excel' : 'Download draft Excel' }}</a>
                    <a v-if="!previewExcel && report?.data.length" :href="pdfPreviewUrl" target="_blank" rel="noopener" class="admin-page-button px-4 py-2.5 text-sm font-semibold"><Eye aria-hidden="true" class="h-4 w-4" /> Preview PDF</a>
                    <a :href="workbookDownloadUrl" class="admin-page-button px-4 py-2.5 text-sm font-semibold" title="All transaction types and batches for the selected filing status"><Download aria-hidden="true" class="h-4 w-4" /> Download Excel (all types)</a>
                </div>
            </div>

            <p v-if="loading" role="status" class="p-6 text-sm text-slate-500">Loading transactions...</p>
            <p v-else-if="errorMessage" role="alert" class="p-6 text-sm text-red-700">{{ errorMessage }} <button type="button" class="font-semibold underline" @click="load()">Retry</button></p>
            <p v-else-if="!type" class="p-6 text-sm text-slate-500">Select a transaction type.</p>
            <template v-else-if="report">
                <div v-if="report.batch_status" class="flex flex-wrap items-center justify-between gap-3 border-b border-brand-100 px-5 py-3 text-sm sm:px-6">
                    <div>
                        <p class="font-semibold capitalize text-slate-800">Batch {{ report.current_page }} · {{ report.batch_status }}</p>
                        <p v-if="report.submitted_at" class="text-slate-600">{{ new Date(report.submitted_at).toLocaleString() }}<span v-if="report.submitted_by"> · {{ report.submitted_by }}</span></p>
                        <p v-if="report.endorsed_at" class="text-slate-600">Endorsed {{ new Date(report.endorsed_at).toLocaleString() }}</p>
                        <p v-else-if="canShowEndorsement && !report.can_endorse" class="text-slate-600">At least one transaction needs two staff approvals before endorsement.</p>
                        <p v-else-if="canShowEndorsement" class="text-slate-600">{{ report.ready_count }} ready to endorse. Filings awaiting approval move to the next available batch.</p>
                        <p v-if="submitError" role="alert" class="mt-1 text-red-700">{{ submitError }}</p>
                    </div>
                    <div v-if="!previewExcel && (canShowEndorsement || canSubmitBatch)" class="flex flex-wrap gap-2">
                        <button v-if="canShowEndorsement" type="button" class="admin-primary-button disabled:opacity-50" :disabled="Boolean(batchAction) || !report.can_endorse" @click="updateBatch('endorse')">
                            {{ batchAction === 'endorse' ? 'Endorsing…' : 'Endorse batch' }}
                        </button>
                        <button v-if="canSubmitBatch" type="button" class="admin-page-button px-4 py-2.5 text-sm font-semibold" :disabled="Boolean(batchAction)" @click="updateBatch('submit')">
                            {{ batchAction === 'submit' ? 'Submitting…' : `Submit batch (${report.transaction_count} transactions)` }}
                        </button>
                    </div>
                </div>
                <div ref="tableViewport" class="max-h-[55dvh] overflow-auto">
                    <table class="w-full min-w-[880px] text-left text-sm">
                        <thead class="admin-table-head sticky top-0 bg-brand-100">
                            <tr :class="{ 'divide-x divide-brand-200': previewExcel }">
                                <th v-for="heading in ['No.', 'Name', 'SC No.', 'TTFO No.', 'Plate No.', 'MV File No.', 'Remarks']" :key="heading" scope="col" class="px-4 py-3">{{ heading }}</th>
                                <th v-if="!previewExcel" scope="col" class="px-4 py-3">View</th>
                            </tr>
                        </thead>
                        <tbody class="admin-table-body">
                            <tr v-for="(row, index) in visibleRows" :key="row.id" :class="{ 'divide-x divide-brand-100': previewExcel }">
                                <td class="px-4 py-3 text-slate-500">{{ pageOffset + index + 1 }}</td>
                                <td class="px-4 py-3 font-medium">{{ row.name || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 font-mono font-semibold">{{ row.sc_number || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ row.ttfo_number || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ row.plate_number || '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ row.mv_file_number || '—' }}</td>
                                <td class="max-w-64 whitespace-pre-line break-words px-4 py-3">{{ row.remarks || '—' }}</td>
                                <td v-if="!previewExcel" class="px-4 py-3"><button type="button" :aria-label="`View transaction for ${row.sc_number}`" class="admin-page-button" @click="emit('view', row.id)"><Eye aria-hidden="true" class="h-4 w-4" /></button></td>
                            </tr>
                            <tr v-if="!report.data.length"><td :colspan="previewExcel ? 7 : 8" class="p-8 text-center text-slate-500">No matching transactions in this batch.</td></tr>
                        </tbody>
                    </table>
                </div>
                <footer class="admin-pagination">
                    <p role="status">
                        <template v-if="rowCount">Showing {{ pageOffset + 1 }}–{{ pageOffset + visibleRows.length }} of {{ rowCount }} transactions</template>
                        <template v-else>0 transactions</template>
                    </p>
                    <nav v-if="pageCount > 1" aria-label="Batch report pagination">
                        <button type="button" :disabled="page === 1" aria-label="Previous page" class="admin-page-button min-h-9" @click="page -= 1">
                            <ChevronLeft aria-hidden="true" class="size-4" />
                        </button>
                        <span class="admin-page-number">Page {{ page }} of {{ pageCount }}</span>
                        <button type="button" :disabled="page === pageCount" aria-label="Next page" class="admin-page-button min-h-9" @click="page += 1">
                            <ChevronRight aria-hidden="true" class="size-4" />
                        </button>
                    </nav>
                </footer>
            </template>
        </dialog>
    </Teleport>
</template>
