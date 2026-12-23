<script setup>
    import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
    import { Head, Link } from '@inertiajs/vue3'
    import { Layers, FileText, Search, Plus, Eye, ChevronLeft, ChevronRight, ChevronDown, SlidersHorizontal, FileCheck, PackageCheck, Tags } from 'lucide-vue-next'
    import AdminPageHeading from '@/Components/AdminPageHeading.vue'
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
    import CreateTransaction from './Create.vue'
    import ShowTransaction from './Show.vue'
    import BatchReport from './BatchReport.vue'
    import CertificateDialog from './CertificateDialog.vue'
    import { transactionTypes } from './transactionTypes'
    import http from '@/lib/http'

    const props = defineProps({ stickerOnly: Boolean, openTransaction: String, myCorrectionsCount: { type: Number, default: 0 }, transactions: { type: Object, required: true }, reportTypes: { type: Array, default: () => [] }, batchNumbers: { type: Array, default: () => [] }, canSubmitBatches: { type: Boolean, default: false }, canPrintCertificates: Boolean, canProcessTransactions: Boolean, filingAttachmentLimits: { type: Object, required: true }, filters: { type: Object, default: () => ({}) } })
    const route = inject('route')
    const pageTitle = computed(() => props.stickerOnly ? 'Sticker Transactions' : 'Transactions')
    const transactions = ref(props.transactions)
    const reportTypes = ref(props.reportTypes)
    const batchNumbers = ref(props.batchNumbers)
    const latestBatch = computed(() => batchNumbers.value.at(-1))
    const filingTypeLabels = new Map(transactionTypes.map(({ value, label }) => [value, label]))
    const typeOptions = computed(() => [
        ...transactionTypes.filter(({ value }) => value !== 'sticker'),
        ...reportTypes.value.filter(({ value }) => !filingTypeLabels.has(value)),
    ])
    const search = ref(props.filters.search ?? '')
    const status = ref(props.filters.status ?? '')
    const type = ref(props.filters.type ?? '')
    const batch = ref(props.filters.batch ?? 'latest')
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
    const certificateDialog = ref(null)
    const updatingStatus = ref(null)

    function show(id) { selectedId.value = id; showOpen.value = true }
    const initialFranchise = ref(null)
    const statuses = ['pending', 'under_review', 'first_approved', 'ready_to_endorse', 'endorsed', 'for_payment', 'ready_to_release', 'released', 'approved', 'rejected', 'cancelled']
    const stickerStatuses = ['pending', 'under_review', 'ready_to_release', 'released', 'approved', 'rejected', 'cancelled']
    const filterSelectClass = 'block h-10 w-full min-w-0 appearance-none truncate rounded-lg border border-slate-200 bg-white px-3 pr-8 text-sm font-normal text-slate-800 focus:border-brand-600 focus:outline-none focus:ring-3 focus:ring-brand-100 disabled:bg-slate-100 disabled:text-slate-500'
    const filterIconClass = 'pointer-events-none absolute top-1/2 right-2.5 size-4 -translate-y-1/2 text-slate-500'
    const statusStyles = {
        pending: 'bg-amber-50 text-amber-800 ring-amber-200',
        under_review: 'bg-blue-50 text-blue-800 ring-blue-200',
        first_approved: 'bg-blue-50 text-blue-800 ring-blue-200',
        ready_to_endorse: 'bg-indigo-50 text-indigo-800 ring-indigo-200',
        endorsed: 'bg-indigo-50 text-indigo-800 ring-indigo-200',
        for_payment: 'bg-amber-50 text-amber-800 ring-amber-200',
        ready_to_release: 'bg-blue-50 text-blue-800 ring-blue-200',
        released: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        approved: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        rejected: 'bg-rose-50 text-rose-800 ring-rose-200',
        cancelled: 'bg-slate-100 text-slate-700 ring-slate-200',
    }
    const hasBatchFilter = computed(() => batch.value === 'latest' ? latestBatch.value != null : batch.value !== 'all')
    const hasFilters = computed(() => Boolean(search.value || status.value || corrections.value || (!props.stickerOnly && (type.value || hasBatchFilter.value))))

    const label = value => value ? value.replaceAll('_', ' ').replace(/\b\w/g, letter => letter.toUpperCase()) : 'Not set'
    const typeLabel = transaction => filingTypeLabels.get(transaction.transaction_type) ?? transaction.transaction_type_name ?? 'Unknown type'
    const filingDate = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })
    const formatTime = value => value ? filingDate.format(new Date(value)) : 'Not set'

    function statusLabel(transaction) {
        if (transaction.needs_correction) return 'Needs correction'
        return label(transaction.status)
    }

    function clearFilters() {
        search.value = ''
        status.value = ''
        type.value = ''
        batch.value = 'all'
        corrections.value = false
    }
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
            const { data } = await http.get(route(props.stickerOnly ? 'transactions.stickers' : 'transactions.index'), {
                params: { search: search.value, status: status.value, type: type.value, batch: batch.value, corrections: corrections.value ? 1 : 0, page },
                signal: current.signal,
            })
            if (current.signal.aborted) return
            if (page > data.transactions.last_page) return await loadTransactions(data.transactions.last_page)
            transactions.value = data.transactions
            reportTypes.value = data.reportTypes
            batchNumbers.value = data.batchNumbers
            myCorrectionsCount.value = data.myCorrectionsCount
        } catch (error) {
            if (!current.signal.aborted) errorMessage.value = 'Unable to load transactions. Refresh the page or try again.'
        } finally { if (request === current) loading.value = false }
    }

    function openCreate() {
        initialFranchise.value = null
        createOpen.value = true
    }

    function created(count) {
        notice.value = count === 1 ? 'Transaction submitted as pending.' : `${count} transactions submitted as pending.`
        loadTransactions()
    }
    function statusUpdated(message) {
        notice.value = message
        reportVersion.value++
        loadTransactions(transactions.value.current_page)
    }

    function batchEndorsed(message) {
        if (batch.value === 'latest') batch.value = 'all'
        statusUpdated(message)
    }

    const canReleaseForPayment = transaction => !props.stickerOnly && transaction.status === 'endorsed'

    async function release(transaction) {
        if (updatingStatus.value) return
        updatingStatus.value = transaction.id
        errorMessage.value = ''
        try {
            const status = transaction.status === 'ready_to_release' ? 'released' : 'for_payment'
            const { data } = await http.patch(route('transactions.status.update', transaction.id), { status })
            statusUpdated(data.message)
        } catch (error) {
            errorMessage.value = Object.values(error.response?.data?.errors ?? {})[0]?.[0]
                ?? 'Unable to release the transaction.'
        } finally {
            updatingStatus.value = null
        }
    }

    watch(search, () => { clearTimeout(searchTimer); request?.abort(); searchTimer = setTimeout(() => loadTransactions(), 300) })
    watch([status, corrections, type, batch], () => loadTransactions())
    watch(() => props.myCorrectionsCount, value => { myCorrectionsCount.value = value })
    function toggleCorrections() {
        corrections.value = !corrections.value
        if (corrections.value) status.value = ''
    }
    watch(() => props.transactions, value => { transactions.value = value })
    watch(() => props.reportTypes, value => { reportTypes.value = value })
    watch(() => props.batchNumbers, value => { batchNumbers.value = value })
    watch(() => props.filters, value => {
        search.value = value.search ?? ''
        status.value = value.status ?? ''
        type.value = value.type ?? ''
        batch.value = value.batch ?? 'latest'
        corrections.value = value.corrections ?? false
    })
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
    <AuthenticatedLayout>
        <Head :title="pageTitle" />

        <div class="admin-page">
            <div class="@container flex w-full min-w-0 flex-1 flex-col gap-5">
                <p v-if="notice" role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ notice }}</p>
                <p v-if="errorMessage" role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ errorMessage }}
                    <button type="button" class="font-semibold underline" @click="loadTransactions()">Retry</button>
                </p>

                <section aria-labelledby="transactions-title" class="admin-panel">
                    <header class="admin-panel-header flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <AdminPageHeading :title="pageTitle" title-id="transactions-title" :icon="stickerOnly ? Tags : FileText" :count="transactions.total">
                            {{ stickerOnly ? 'File sticker applications and track approval and release.' : 'File transactions, track approvals, and review corrections.' }}
                        </AdminPageHeading>
                        <div class="flex flex-wrap items-center gap-3">
                            <button v-if="!stickerOnly" type="button" class="admin-page-button min-h-10 gap-2 px-4 text-sm font-semibold" @click="reportOpen = true">
                                <Layers aria-hidden="true" class="size-4" />
                                Batch Report
                            </button>
                            <Link v-if="!stickerOnly" :href="route('transactions.stickers')" class="admin-page-button min-h-10">
                                <Tags aria-hidden="true" class="size-4" />
                                Sticker Transactions
                            </Link>
                            <button type="button" class="admin-primary-button min-h-10" @click="openCreate()">
                                <Plus aria-hidden="true" class="size-4" />
                                {{ stickerOnly ? 'New Sticker Transaction' : 'New Transaction' }}
                            </button>
                        </div>
                    </header>

                    <div class="admin-panel-header space-y-4 px-4 py-4 sm:px-5 sm:py-5">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h2 class="flex items-center gap-2 text-sm font-semibold text-slate-800">
                                <SlidersHorizontal aria-hidden="true" class="size-4 text-brand-700" />
                                Filters
                            </h2>
                            <div class="flex flex-wrap items-center gap-2">
                                <button v-if="hasFilters" type="button" class="rounded-lg px-2.5 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-brand-600" @click="clearFilters">
                                    Clear filters
                                </button>
                                <button type="button" class="admin-page-button gap-2 rounded-lg text-sm font-semibold"
                                    :class="corrections ? 'border-rose-300 bg-rose-50 text-rose-800 hover:bg-rose-100' : ''"
                                    :aria-pressed="corrections" @click="toggleCorrections">
                                    My corrections
                                    <span class="rounded-full px-2 py-0.5 text-xs font-semibold tabular-nums"
                                        :class="myCorrectionsCount ? 'bg-rose-100 text-rose-800' : 'bg-slate-100 text-slate-600'">{{ myCorrectionsCount }}</span>
                                </button>
                            </div>
                        </div>

                        <div class="grid gap-3 @md:grid-cols-2 @3xl:grid-cols-[1.2fr_1.2fr_0.85fr_0.85fr]">
                            <label class="block min-w-0 text-sm font-medium text-slate-700">
                                Franchise number
                                <span class="relative mt-1.5 block">
                                    <Search aria-hidden="true" class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-500" />
                                    <input v-model="search" type="search" maxlength="255" placeholder="Search franchise number" class="admin-search h-10 rounded-lg border-slate-200 bg-white pl-9" />
                                </span>
                            </label>
                            <label v-if="!stickerOnly" class="block min-w-0 text-sm font-medium text-slate-700">
                                Transaction type
                                <span class="relative mt-1.5 block">
                                    <select v-model="type" :class="filterSelectClass">
                                        <option value="">All types</option>
                                        <option v-for="option in typeOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                                    </select>
                                    <ChevronDown aria-hidden="true" :class="filterIconClass" />
                                </span>
                            </label>
                            <label v-if="!stickerOnly" class="block min-w-0 text-sm font-medium text-slate-700">
                                Batch
                                <span class="relative mt-1.5 block">
                                    <select v-model="batch" :class="filterSelectClass">
                                        <option value="latest">{{ latestBatch == null ? 'Latest batch' : `Latest batch (${latestBatch})` }}</option>
                                        <option value="all">All batches</option>
                                        <option v-if="typeof batch === 'number' && !batchNumbers.includes(batch)" :value="batch">Batch {{ batch }}</option>
                                        <option v-for="number in batchNumbers" :key="number" :value="number">Batch {{ number }}</option>
                                    </select>
                                    <ChevronDown aria-hidden="true" :class="filterIconClass" />
                                </span>
                            </label>
                            <label class="block min-w-0 text-sm font-medium text-slate-700">
                                Status
                                <span class="relative mt-1.5 block">
                                    <select v-model="status" :disabled="corrections" :class="filterSelectClass">
                                        <option value="">{{ corrections ? 'Needs correction' : 'All statuses' }}</option>
                                        <option v-for="value in stickerOnly ? stickerStatuses : statuses" :key="value" :value="value">{{ label(value) }}</option>
                                    </select>
                                    <ChevronDown aria-hidden="true" :class="filterIconClass" />
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="min-w-0" :aria-busy="loading">
                        <table v-if="transactions.data.length" class="block w-full text-left text-sm @3xl:table" role="table" aria-label="Transactions">
                            <thead class="admin-table-head hidden @3xl:table-header-group" role="rowgroup">
                                <tr role="row">
                                    <th scope="col" class="px-5 py-3" role="columnheader">Franchise number</th>
                                    <th scope="col" class="px-3 py-3" role="columnheader">Transaction type</th>
                                    <th scope="col" class="px-3 py-3" role="columnheader">Status</th>
                                    <th scope="col" class="px-3 py-3" role="columnheader">Created</th>
                                    <th scope="col" class="px-3 py-3" role="columnheader">Processed by</th>
                                    <th scope="col" class="px-5 py-3 text-right" role="columnheader">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="grid gap-3 bg-slate-50/75 p-3 @3xl:table-row-group @3xl:divide-y @3xl:divide-slate-100 @3xl:bg-white @3xl:p-0" role="rowgroup">
                                <tr v-for="transaction in transactions.data" :key="transaction.id" role="row"
                                    class="grid min-w-0 grid-cols-2 items-start gap-x-3 gap-y-3 rounded-xl border border-slate-200 px-3 py-3 odd:bg-white even:bg-white @3xl:table-row @3xl:border-0 @3xl:even:bg-slate-50/70 @3xl:hover:bg-brand-50/55">
                                    <th scope="row" class="min-w-0 self-center font-semibold wrap-anywhere text-slate-900 @3xl:px-5 @3xl:py-3.5" role="rowheader">
                                        <span class="mb-0.5 block text-xs font-medium text-slate-500 @3xl:hidden">Franchise number</span>
                                        {{ transaction.franchise?.franchise_number || 'Not assigned' }}
                                    </th>
                                    <td class="col-start-1 row-start-2 min-w-0 self-start text-slate-800 @3xl:px-3 @3xl:py-3.5" role="cell">
                                        <span class="block font-medium wrap-anywhere">{{ typeLabel(transaction) }}</span>
                                        <span v-if="!stickerOnly" class="mt-1 block text-xs text-slate-500">{{ transaction.batch_number == null ? 'No batch' : `Batch ${transaction.batch_number}` }}</span>
                                    </td>
                                    <td class="col-start-2 row-start-2 min-w-0 text-right @3xl:px-3 @3xl:py-3.5 @3xl:text-left" role="cell">
                                        <span class="inline-block rounded-md px-2 py-1 text-xs leading-snug font-semibold ring-1 ring-inset"
                                            :class="transaction.needs_correction ? statusStyles.rejected : (statusStyles[transaction.status] ?? statusStyles.cancelled)">
                                            {{ statusLabel(transaction) }}
                                        </span>
                                    </td>
                                    <td class="min-w-0 border-t border-slate-100 pt-2 text-slate-700 @3xl:border-0 @3xl:px-3 @3xl:py-3.5" role="cell">
                                        <span class="mb-0.5 block text-xs font-medium text-slate-500 @3xl:hidden">Created</span>
                                        <time :datetime="transaction.created_at ?? undefined" :title="transaction.created_at ? new Date(transaction.created_at).toLocaleString() : undefined">{{ formatTime(transaction.created_at) }}</time>
                                    </td>
                                    <td class="min-w-0 border-t border-slate-100 pt-2 text-right wrap-anywhere text-slate-700 @3xl:border-0 @3xl:px-3 @3xl:py-3.5 @3xl:text-left" role="cell">
                                        <span class="mb-0.5 block text-xs font-medium text-slate-500 @3xl:hidden">Processed by</span>
                                        {{ transaction.creator?.name ?? 'Unknown' }}
                                    </td>
                                    <td class="col-start-2 row-start-1 text-right @3xl:px-5 @3xl:py-3.5" role="cell">
                                        <button type="button" class="admin-page-button min-h-9 gap-1.5 rounded-lg px-2.5 text-xs font-semibold"
                                            :aria-label="`View ${typeLabel(transaction)} transaction for ${transaction.franchise?.franchise_number ?? 'unassigned franchise'}`" @click="show(transaction.id)">
                                            <Eye aria-hidden="true" class="size-4" />
                                            
                                        </button>
                                        <button v-if="canProcessTransactions && transaction.franchise && (canReleaseForPayment(transaction) || transaction.status === 'ready_to_release')"
                                            type="button" class="admin-page-button mt-1 min-h-9 gap-1.5 rounded-lg px-2.5 text-xs font-semibold"
                                            :disabled="Boolean(updatingStatus)" :aria-label="canReleaseForPayment(transaction) ? 'Release for payment' : 'Release transaction'"
                                            :title="canReleaseForPayment(transaction) ? 'Release for payment' : 'Release transaction'" @click="release(transaction)">
                                            <PackageCheck aria-hidden="true" class="size-4" />
                                        </button>
                                        <button v-if="canPrintCertificates && transaction.franchise && ['for_payment', 'ready_to_release', 'released', 'approved'].includes(transaction.status)"
                                            type="button" class="admin-page-button mt-1 min-h-9 gap-1.5 rounded-lg px-2.5 text-xs font-semibold"
                                            :aria-label="transaction.status === 'for_payment' ? 'Generate franchise certificate' : 'View franchise certificate'"
                                            :title="transaction.status === 'for_payment' ? 'Generate franchise certificate' : 'View franchise certificate'"
                                            @click="certificateDialog.show(transaction)">
                                            <FileCheck aria-hidden="true" class="size-4" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <div v-else class="px-5 py-14 text-center">
                            <FileText aria-hidden="true" class="mx-auto mb-3 size-8 text-slate-400" />
                            <p class="font-semibold text-slate-800">{{ loading ? 'Loading transactions…' : 'No transactions found' }}</p>
                            <p v-if="!loading" class="mt-1 text-sm text-slate-500">
                                {{ search || status || type || hasBatchFilter ? 'Try another search or clear the filters.' : corrections ? 'You have no transactions awaiting correction.' : 'Create a transaction to start tracking it here.' }}
                            </p>
                        </div>
                    </div>

                    <footer class="admin-pagination">
                        <p role="status">
                            <template v-if="loading">Loading transactions…</template>
                            <template v-else-if="transactions.total">Showing {{ transactions.from }}–{{ transactions.to }} of {{ transactions.total }} transactions</template>
                            <template v-else>0 transactions</template>
                        </p>
                        <nav aria-label="Transaction pagination">
                            <button type="button" :disabled="loading || !transactions.prev_page_url" aria-label="Previous page" class="admin-page-button min-h-9" @click="loadTransactions(transactions.current_page - 1)">
                                <ChevronLeft aria-hidden="true" class="size-4" />
                                Previous
                            </button>
                            <span class="admin-page-number">Page {{ transactions.current_page }} of {{ transactions.last_page }}</span>
                            <button type="button" :disabled="loading || !transactions.next_page_url" aria-label="Next page" class="admin-page-button min-h-9" @click="loadTransactions(transactions.current_page + 1)">
                                Next
                                <ChevronRight aria-hidden="true" class="size-4" />
                            </button>
                        </nav>
                    </footer>
                </section>
            </div>
        </div>

        <BatchReport v-if="!stickerOnly" v-model:open="reportOpen" :types="typeOptions" :can-submit="canSubmitBatches" :statuses="statuses" :version="reportVersion" @view="show" @endorsed="batchEndorsed" />
        <CertificateDialog v-if="canPrintCertificates" ref="certificateDialog" @generated="statusUpdated" />
        <ShowTransaction v-model:open="showOpen" :transaction-id="selectedId" @status-updated="statusUpdated" @report-fields-updated="reportVersion++" />
        <CreateTransaction v-model:open="createOpen" :sticker-filing="stickerOnly" :initial-franchise="initialFranchise" :attachment-limits="filingAttachmentLimits" @created="created" />
    </AuthenticatedLayout>
</template>
