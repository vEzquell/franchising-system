<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { Layers, FileText, Search, Plus, Eye, ChevronLeft, ChevronRight } from 'lucide-vue-next'
import AdminPageHeading from '@/Components/AdminPageHeading.vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import CreateTransaction from './Create.vue'
import ShowTransaction from './Show.vue'
import BatchReport from './BatchReport.vue'
import http from '@/lib/http'
const props = defineProps({ openTransaction: String, myCorrectionsCount: { type: Number, default: 0 }, transactions: { type: Object, required: true }, reportTypes: { type: Array, default: () => [] }, canSubmitBatches: { type: Boolean, default: false }, filingAttachmentLimits: { type: Object, required: true }, filters: { type: Object, default: () => ({ search: '', status: '' }) } })
const route = inject('route')
const page = usePage()
const canViewFranchise = computed(() => page.props.auth?.isSuperAdmin || page.props.auth?.permissions?.includes('view franchise'))
const transactions = ref(props.transactions)
const reportTypes = ref(props.reportTypes)
const search = ref(props.filters.search ?? '')
const status = ref(props.filters.status ?? '')
const corrections = ref(props.filters.corrections ?? false)
const myCorrectionsCount = ref(props.myCorrectionsCount)
const loading = ref(false)
const errorMessage = ref('')
const notice = ref('')
const createOpen = ref(false)
const showOpen = ref(false)
const reportOpen = ref(false)
const reportVersion = ref(0)
const selectedId = ref(null)
function show(id) { selectedId.value = id; showOpen.value = true }
const initialFranchise = ref(null)
const statuses = ['pending', 'under_review', 'approved', 'rejected', 'cancelled']
const label = value => value ? value.replaceAll('_', ' ').replace(/\b\w/g, letter => letter.toUpperCase()) : 'Not set'
const formatTime = value => value ? new Date(value).toLocaleString() : 'Not set'
let request
let searchTimer
let shortcutRequest
async function loadTransactions(page = 1) {
    clearTimeout(searchTimer)
    request?.abort()
    const current = new AbortController()
    request = current
    loading.value = true
    errorMessage.value = ''
    try {
        const { data } = await http.get(route('transactions.index'), { params: { search: search.value, status: status.value, corrections: corrections.value ? 1 : 0, page }, signal: current.signal })
        if (current.signal.aborted) return
        if (page > data.transactions.last_page) return await loadTransactions(data.transactions.last_page)
        transactions.value = data.transactions
        reportTypes.value = data.reportTypes
        myCorrectionsCount.value = data.myCorrectionsCount
    } catch (error) {
        if (!current.signal.aborted) errorMessage.value = 'Unable to load transactions. Refresh the page or try again.'
    } finally { if (request === current) loading.value = false }
}
function openCreate() { initialFranchise.value = null; createOpen.value = true }
function created(count) {
    notice.value = count === 1 ? 'Transaction submitted as pending.' : `${count} transactions submitted as pending.`
    loadTransactions()
}
function statusUpdated(message) { notice.value = message; reportVersion.value++; loadTransactions(transactions.value.current_page) }
watch(search, () => { clearTimeout(searchTimer); request?.abort(); searchTimer = setTimeout(() => loadTransactions(), 300) })
watch([status, corrections], () => loadTransactions())
watch(() => props.myCorrectionsCount, value => { myCorrectionsCount.value = value })
function toggleCorrections() {
    corrections.value = !corrections.value
    if (corrections.value) status.value = ''
}
watch(() => props.transactions, value => { transactions.value = value })
watch(() => props.reportTypes, value => { reportTypes.value = value })
watch(() => props.filters, value => { search.value = value.search ?? ''; status.value = value.status ?? ''; corrections.value = value.corrections ?? false })
watch(() => props.openTransaction, id => { if (id) show(id) })
onMounted(async () => {
    if (props.openTransaction) { show(props.openTransaction); return }
    const params = new URLSearchParams(window.location.search)
    if (params.get('create') !== '1') return
    if (params.get('franchise')) {
        shortcutRequest = new AbortController()
        try {
            const { data } = await http.get(route('transactions.franchises'), { params: { id: params.get('franchise') }, signal: shortcutRequest.signal })
            if (shortcutRequest.signal.aborted) return
            initialFranchise.value = data.franchises[0] ?? null
        } catch (error) {
            if (shortcutRequest.signal.aborted) return
            errorMessage.value = 'Unable to preselect the franchise. Search for it in the transaction form.'
        }
    }
    createOpen.value = true
})
onBeforeUnmount(() => { clearTimeout(searchTimer); request?.abort(); shortcutRequest?.abort() })
</script>
<template>
    <Head title="Transactions" />
    <AuthenticatedLayout>
        <div class="admin-page">
            <p v-if="notice" role="status" class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-800">{{ notice }}</p>
            <p v-if="errorMessage" role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ errorMessage }} <button type="button" class="underline" @click="loadTransactions()">Retry</button></p>
            <p v-if="loading" role="status" class="mb-3 text-sm text-gray-500">Loading transactions...</p>
            <div class="admin-panel">
                <div class="admin-panel-header flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <AdminPageHeading title="Transactions" :icon="FileText" :count="transactions.total">
                        Create and track franchise transaction requests.
                    </AdminPageHeading>
                    <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div class="relative"><Search aria-hidden="true" class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[#2196F3]" /><input v-model="search" aria-label="Search transactions by franchise number" type="search" maxlength="255" placeholder="Search franchise number..." class="admin-search sm:w-64" /></div>
                        <select v-model="status" :disabled="corrections" aria-label="Filter transactions by status" class="rounded-lg border border-[#90CAF9] bg-white px-3 py-2.5 text-sm"><option value="">All statuses</option><option v-for="value in statuses" :key="value" :value="value">{{ label(value) }}</option></select>
                        <button type="button" class="admin-page-button" :class="{ 'border-red-200 bg-red-50 text-red-800': myCorrectionsCount || corrections }"
                            :aria-pressed="corrections" @click="toggleCorrections">My corrections ({{ myCorrectionsCount }})</button>
                        <button type="button" class="admin-page-button justify-center px-4 py-2.5 text-sm font-semibold" @click="reportOpen = true"><Layers aria-hidden="true" class="h-4 w-4" /> Batch Report</button>
                        <button type="button" class="admin-primary-button" @click="openCreate"><Plus class="h-4 w-4" /> New Transaction</button>
                    </div>
                </div>
                <div class="overflow-x-auto" :aria-busy="loading">
                    <table class="w-full min-w-[1000px] text-left text-sm">
                        <thead class="admin-table-head"><tr><th scope="col" class="px-5 py-4">#</th><th scope="col" class="px-5 py-4">Franchise number</th><th scope="col" class="px-5 py-4">Type</th><th scope="col" class="px-5 py-4">Status</th><th scope="col" class="px-5 py-4">Created</th><th scope="col" class="px-5 py-4">Created by</th><th scope="col" class="px-5 py-4">Approved by</th><th scope="col" class="px-5 py-4">Actions</th></tr></thead>
                        <tbody class="admin-table-body">
                            <tr v-for="(transaction, index) in transactions.data" :key="transaction.id" class="hover:bg-blue-50/50"><td class="px-5 py-4 text-gray-500">{{ transactions.from + index }}</td><td class="px-5 py-4 font-semibold text-gray-800">{{ transaction.franchise?.franchise_number || 'Not assigned' }}</td><td class="px-5 py-4">{{ transaction.transaction_type_name ?? 'Unknown type' }}</td><td class="px-5 py-4"><span class="rounded-full px-3 py-1 text-xs font-semibold" :class="transaction.status === 'approved' ? 'bg-green-50 text-green-700' : transaction.status === 'rejected' ? 'bg-red-50 text-red-700' : 'bg-blue-50 text-blue-800'">{{ transaction.needs_correction ? 'Needs correction' : transaction.status === 'under_review' && transaction.first_approved_at ? 'Awaiting second approval' : label(transaction.status) }}</span></td><td class="px-5 py-4 text-gray-500">{{ formatTime(transaction.created_at) }}</td><td class="px-5 py-4">{{ transaction.creator?.name ?? 'Unknown' }}</td><td class="px-5 py-4">{{ transaction.status === 'approved' ? (transaction.approver?.name ?? 'Unknown') : '—' }}</td>
                                <td class="px-5 py-4">
                                    <div class="flex items-center gap-2">
                                        <button type="button" title="View transaction and attachments" :aria-label="`View ${transaction.transaction_type_name ?? 'Unknown type'} transaction for ${transaction.franchise?.franchise_number ?? 'unassigned franchise'}`" class="rounded-lg bg-blue-50 p-2 text-[#0D47A1]" @click="show(transaction.id)"><Eye class="h-4 w-4" /></button>
                                        <a v-if="canViewFranchise && transaction.franchise" :href="route('transactions.pa', { transaction: transaction.id })" target="_blank" rel="noopener" title="Open PA PDF in a new tab" :aria-label="`Open PA PDF for ${transaction.franchise.franchise_number} in a new tab`" class="rounded-lg bg-blue-50 p-2 text-xs font-semibold leading-4 text-blue-700 hover:bg-blue-100">PA</a>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!transactions.data.length"><td colspan="8" class="px-5 py-16 text-center"><FileText class="mx-auto mb-3 h-10 w-10 text-[#2196F3]" /><p class="font-medium text-gray-700">No transactions found</p><p class="mt-1 text-gray-500">{{ search || status ? 'Try another search or filter.' : corrections ? 'You have no transactions awaiting correction.' : 'Start with New Transaction.' }}</p></td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="admin-pagination"><p class="text-sm text-gray-500">Showing {{ transactions.from ?? 0 }} to {{ transactions.to ?? 0 }} of {{ transactions.total }} transactions</p><nav aria-label="Transaction pagination"><button type="button" :disabled="loading || !transactions.prev_page_url" aria-label="Previous page" class="admin-page-button" @click="loadTransactions(transactions.current_page - 1)"><ChevronLeft class="h-4 w-4" /></button><span class="admin-page-number">Page {{ transactions.current_page }} of {{ transactions.last_page }}</span><button type="button" :disabled="loading || !transactions.next_page_url" aria-label="Next page" class="admin-page-button" @click="loadTransactions(transactions.current_page + 1)"><ChevronRight class="h-4 w-4" /></button></nav></div>
            </div>
        </div>
        <BatchReport v-model:open="reportOpen" :types="reportTypes" :can-submit="canSubmitBatches" :statuses="statuses" :version="reportVersion" @view="show" />
        <ShowTransaction v-model:open="showOpen" :transaction-id="selectedId" @status-updated="statusUpdated" @report-fields-updated="reportVersion++" />
        <CreateTransaction v-model:open="createOpen" :initial-franchise="initialFranchise" :attachment-limits="filingAttachmentLimits" @created="created" />
    </AuthenticatedLayout>
</template>
