<script setup>
    import { inject, onBeforeUnmount, ref, watch } from 'vue'
    import { Head, usePage } from '@inertiajs/vue3'
    import { AlertCircle, CheckCircle2, Eye, FileText, Search, Paperclip, ChevronLeft, ChevronRight, Loader2, Plus, X } from 'lucide-vue-next'
    import AdminPageHeading from '@/Components/AdminPageHeading.vue'
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
    import Documents from './Documents.vue'
    import CreatePrevious from './CreatePrevious.vue'
    import { formatOwnerName } from '@/lib/formatOwnerName'
    import http from '@/lib/http'
    const props = defineProps({ ownerships: { type: Object, required: true }, filters: { type: Object, default: () => ({ search: '', period: '' }) }, today: { type: String, required: true } })
    const route = inject('route')
    const page = usePage()
    const ownerships = ref(props.ownerships)
    const search = ref(props.filters.search ?? '')
    const period = ref(props.filters.period ?? '')
    const loading = ref(false)
    const errorMessage = ref('')
    const notice = ref('')
    const documentsOpen = ref(false)
    const addingOwnership = ref(false)
    const documentsMode = ref('view')
    const selectedId = ref(null)
    let request
    let timer

    const fullName = owner => formatOwnerName(owner) || 'Unknown owner'
    const date = value => value?.slice(0, 10) ?? ''

    const periodOptions = [
        { value: '', label: 'All' },
        { value: 'current', label: 'Current' },
        { value: 'previous', label: 'Previous' },
        { value: 'upcoming', label: 'Upcoming' },
    ]
    const periodStyles = {
        Current: { badge: 'bg-emerald-50/90 text-emerald-800 ring-emerald-600/20', dot: 'bg-emerald-500' },
        Previous: { badge: 'bg-slate-100 text-slate-700 ring-slate-500/20', dot: 'bg-slate-400' },
        Upcoming: { badge: 'bg-amber-50/90 text-amber-800 ring-amber-600/20', dot: 'bg-amber-500' },
    }

    function state(ownership) {
        if (ownership.awaiting_transfer_approval || date(ownership.started_at) > props.today) return 'Upcoming'
        return ownership.ended_at && date(ownership.ended_at) <= props.today ? 'Previous' : 'Current'
    }
    function openDocuments(ownership, mode) {
        selectedId.value = ownership.id
        documentsMode.value = mode
        documentsOpen.value = true
    }
    function uploaded() { notice.value = 'Ownership documents uploaded.'; load(ownerships.value.current_page) }
    function deleted() { notice.value = 'Attachment deleted.'; load(ownerships.value.current_page) }
    function added(franchiseNumber) {
        notice.value = 'Previous ownership added.'
        const periodChanged = period.value !== 'previous'
        const searchChanged = search.value !== franchiseNumber
        search.value = franchiseNumber
        period.value = 'previous'
        if (!periodChanged && !searchChanged) load()
    }
    async function load(page = 1) {
        clearTimeout(timer)
        request?.abort()
        const current = new AbortController()
        request = current
        loading.value = true
        errorMessage.value = ''
        try {
            const { data } = await http.get(route('ownerships.index'), { params: { search: search.value, period: period.value, page }, signal: current.signal })
            if (current.signal.aborted) return
            if (page > data.ownerships.last_page) return await load(data.ownerships.last_page)
            ownerships.value = data.ownerships
        } catch (error) { if (!current.signal.aborted) errorMessage.value = 'Unable to load ownership records. Refresh the page or try again.' }
        finally { if (request === current) loading.value = false }
    }
    watch(search, () => { clearTimeout(timer); request?.abort(); timer = setTimeout(() => load(), 300) })
    watch(period, () => load())
    watch(() => props.ownerships, value => { ownerships.value = value })
    watch(() => props.filters, value => { search.value = value.search ?? ''; period.value = value.period ?? '' })
    onBeforeUnmount(() => { clearTimeout(timer); request?.abort() })
</script>
<template>
    <AuthenticatedLayout>
        <Head title="Ownership" />

        <div class="admin-page">
            <div class="flex w-full min-w-0 flex-1 flex-col gap-5">
                <div v-if="notice" role="status" class="flex items-center justify-between gap-3 rounded-xl border border-emerald-200/80 bg-emerald-50/90 px-4 py-3 text-sm font-medium text-emerald-900 shadow-xs">
                    <div class="flex items-center gap-2.5">
                        <CheckCircle2 aria-hidden="true" class="h-4 w-4 shrink-0 text-emerald-600" />
                        <span>{{ notice }}</span>
                    </div>
                    <button type="button" aria-label="Dismiss notice" class="rounded-lg p-1 text-emerald-700 hover:bg-emerald-100" @click="notice = ''">
                        <X aria-hidden="true" class="h-4 w-4" />
                    </button>
                </div>
                <div v-if="errorMessage" role="alert" class="flex items-center justify-between gap-3 rounded-xl border border-rose-200/80 bg-rose-50/90 px-4 py-3 text-sm font-medium text-rose-900 shadow-xs">
                    <div class="flex items-center gap-2.5">
                        <AlertCircle aria-hidden="true" class="h-4 w-4 shrink-0 text-rose-600" />
                        <span>{{ errorMessage }}</span>
                    </div>
                    <button type="button" class="shrink-0 rounded-lg bg-white px-3 py-1 text-xs font-semibold text-rose-800 shadow-2xs ring-1 ring-inset ring-rose-300 hover:bg-rose-50" @click="load()">Retry</button>
                </div>

                <div class="admin-panel">
                    <div class="admin-panel-header space-y-4">
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <AdminPageHeading title="Ownership" :icon="FileText" :count="ownerships.total">
                                Browse ownership history and franchise documents.
                            </AdminPageHeading>

                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                                <div class="relative flex-1 sm:w-72">
                                    <Search aria-hidden="true" class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-brand-700" />
                                    <input
                                        v-model="search"
                                        type="search"
                                        aria-label="Search ownership by franchise number or owner"
                                        maxlength="255"
                                        placeholder="Franchise # or owner..."
                                        class="admin-search pr-9"
                                    />
                                    <Loader2 v-if="loading" aria-hidden="true" class="absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 animate-spin text-brand-700" />
                                    <button v-else-if="search" type="button" aria-label="Clear search" class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-md p-0.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" @click="search = ''">
                                        <X aria-hidden="true" class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                                <button type="button" class="admin-primary-button" @click="addingOwnership = true">
                                    <Plus aria-hidden="true" class="h-4 w-4" />
                                    Add Ownership
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                            <div role="group" aria-label="Filter by ownership period" class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="option in periodOptions"
                                    :key="option.value"
                                    type="button"
                                    :aria-pressed="period === option.value"
                                    class="rounded-full px-3 py-1 text-xs font-semibold transition-colors"
                                    :class="period === option.value ? 'bg-brand-900 text-white shadow-2xs' : 'bg-brand-100/60 text-brand-900/80 hover:bg-brand-100 hover:text-brand-900'"
                                    @click="period = option.value"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                            <p v-if="loading" role="status" class="text-xs font-medium text-brand-700">Updating records…</p>
                        </div>
                    </div>

                    <div class="overflow-x-auto" :aria-busy="loading">
                        <table class="w-full min-w-[850px] text-left text-sm">
                            <thead class="admin-table-head">
                                <tr>
                                    <th scope="col" class="px-5 py-3.5">#</th>
                                    <th scope="col" class="px-5 py-3.5">Franchise number</th>
                                    <th scope="col" class="px-5 py-3.5">Owner</th>
                                    <th scope="col" class="px-5 py-3.5">Started</th>
                                    <th scope="col" class="px-5 py-3.5">Ended</th>
                                    <th scope="col" class="px-5 py-3.5">Period</th>
                                    <th scope="col" class="px-5 py-3.5">Documents</th>
                                    <th scope="col" class="px-5 py-3.5 text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="admin-table-body" :class="{ 'opacity-60': loading }">
                                <tr v-for="(ownership, index) in ownerships.data" :key="ownership.id" class="transition-colors hover:bg-brand-100/30">
                                    <td class="px-5 py-4 font-mono text-xs text-slate-400">{{ ownerships.from + index }}</td>
                                    <td class="px-5 py-4 font-mono font-bold tracking-tight text-slate-900">{{ ownership.franchise?.franchise_number }}</td>
                                    <td class="px-5 py-4 font-medium text-slate-800">{{ fullName(ownership.owner) }}</td>
                                    <td class="px-5 py-4 text-xs font-medium text-slate-600">{{ ownership.awaiting_transfer_approval ? 'On approval' : date(ownership.started_at) }}</td>
                                    <td class="px-5 py-4 text-xs font-medium text-slate-600">{{ ownership.awaiting_transfer_approval ? '—' : date(ownership.ended_at) || 'Present' }}</td>
                                    <td class="px-5 py-4">
                                        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset" :class="periodStyles[state(ownership)].badge">
                                            <span class="h-1.5 w-1.5 rounded-full" :class="periodStyles[state(ownership)].dot"></span>
                                            {{ state(ownership) }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-4 text-xs font-medium tabular-nums text-slate-600">{{ ownership.attachments_count }}</td>
                                    <td class="px-5 py-4">
                                        <div v-if="!ownership.awaiting_transfer_approval" class="flex items-center justify-center gap-1.5">
                                            <button type="button" title="View attachments" :aria-label="`View attachments for ${fullName(ownership.owner)}`" class="rounded-xl border border-slate-200/80 bg-white p-2 text-slate-600 shadow-2xs transition-colors hover:border-brand-300 hover:bg-brand-100/60 hover:text-brand-900" @click="openDocuments(ownership, 'view')">
                                                <Eye aria-hidden="true" class="h-4 w-4" />
                                            </button>
                                            <button type="button" title="Add attachments" :aria-label="`Add attachments for ${fullName(ownership.owner)}`" class="rounded-xl border border-brand-200/80 bg-brand-50/70 p-2 text-brand-900 shadow-2xs transition-colors hover:border-brand-300 hover:bg-brand-100" @click="openDocuments(ownership, 'add')">
                                                <Paperclip aria-hidden="true" class="h-4 w-4" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!ownerships.data.length">
                                    <td colspan="8" class="px-5 py-16 text-center">
                                        <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-100 text-brand-700">
                                            <FileText aria-hidden="true" class="h-6 w-6" />
                                        </div>
                                        <p class="text-sm font-semibold text-slate-800">No ownership records found</p>
                                        <p class="mt-1 text-xs text-slate-500">{{ search || period ? 'Try adjusting your search or period filter.' : 'Assign a franchise to an owner on the Owners page.' }}</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="admin-pagination">
                        <p class="text-xs font-medium text-slate-500">
                            Showing <span class="font-semibold text-slate-700">{{ ownerships.from ?? 0 }}</span> to
                            <span class="font-semibold text-slate-700">{{ ownerships.to ?? 0 }}</span> of
                            <span class="font-semibold text-slate-700">{{ ownerships.total }}</span> records
                        </p>
                        <nav aria-label="Ownership pagination">
                            <button type="button" :disabled="loading || !ownerships.prev_page_url" aria-label="Previous page" class="admin-page-button" @click="load(ownerships.current_page - 1)">
                                <ChevronLeft aria-hidden="true" class="h-4 w-4" /> Prev
                            </button>
                            <span class="admin-page-number">Page {{ ownerships.current_page }} of {{ ownerships.last_page }}</span>
                            <button type="button" :disabled="loading || !ownerships.next_page_url" aria-label="Next page" class="admin-page-button" @click="load(ownerships.current_page + 1)">
                                Next <ChevronRight aria-hidden="true" class="h-4 w-4" />
                            </button>
                        </nav>
                    </div>
                </div>
            </div>
        </div>

        <Documents v-model:open="documentsOpen" :ownership-id="selectedId" :mode="documentsMode" @uploaded="uploaded" @deleted="deleted" />
        <CreatePrevious v-if="addingOwnership" :today="today" :can-create-owner="Boolean(page.props.auth?.isSuperAdmin || page.props.auth?.permissions?.includes('view owners'))" @saved="added" @close="addingOwnership = false" />
    </AuthenticatedLayout>
</template>
