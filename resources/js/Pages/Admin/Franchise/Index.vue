<script setup>
import { inject, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import {
    AlertCircle,
    ArrowLeftRight,
    Car,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    Eye,
    FileText,
    Loader2,
    Pencil,
    Plus,
    Search,
    X,
} from 'lucide-vue-next'
import AdminPageHeading from '@/Components/AdminPageHeading.vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { formatOwnerName as ownerName } from '@/lib/formatOwnerName'
import http from '@/lib/http'
import CreateFranchise from './Create.vue'
import AssignVehicle from './AssignVehicle.vue'
import ViewFranchise from './ViewFranchise.vue'

const props = defineProps({
    franchises: { type: Object, required: true },
    filters: { type: Object, default: () => ({ search: '', status: '' }) },
    canEditFranchise: Boolean,
})
const route = inject('route')
const franchises = ref(props.franchises)
const search = ref(props.filters.search ?? '')
const status = ref(props.filters.status ?? '')
const loading = ref(false)
const loadError = ref('')
let searchTimer
let listRequest

const statusConfig = {
    active: {
        badge: 'bg-emerald-50/90 text-emerald-800 ring-emerald-600/20',
        dot: 'bg-emerald-500',
    },
    expired: {
        badge: 'bg-rose-50/90 text-rose-800 ring-rose-600/20',
        dot: 'bg-rose-500',
    },
    suspended: {
        badge: 'bg-amber-50/90 text-amber-800 ring-amber-600/20',
        dot: 'bg-amber-500',
    },
    unavailable: {
        badge: 'bg-slate-100 text-slate-700 ring-slate-500/20',
        dot: 'bg-slate-400',
    },
}

const statusOptions = [
    { value: '', label: 'All' },
    { value: 'active', label: 'Active' },
    { value: 'expired', label: 'Expired' },
    { value: 'suspended', label: 'Suspended' },
    { value: 'unavailable', label: 'Unavailable' },
]

const statusLabel = value => (value ? value.charAt(0).toUpperCase() + value.slice(1) : 'Unknown')

const formatDate = value => {
    if (!value) return 'Not set'
    const date = new Date(`${value.slice(0, 10)}T00:00:00`)
    return Number.isNaN(date.getTime())
        ? 'Not set'
        : date.toLocaleDateString('en-US', {
              month: 'short',
              day: 'numeric',
              year: 'numeric',
          })
}

async function loadFranchises(page = 1) {
    clearTimeout(searchTimer)
    listRequest?.abort()
    const request = new AbortController()
    listRequest = request
    loading.value = true
    loadError.value = ''
    try {
        const { data } = await http.get(route('franchise.index'), {
            params: { search: search.value, status: status.value, page },
            signal: request.signal,
        })
        if (request.signal.aborted) return
        if (page > data.franchises.last_page) {
            await loadFranchises(data.franchises.last_page)
            return
        }
        franchises.value = data.franchises
    } catch (error) {
        if (request.signal.aborted) return
        loadError.value =
            error.response?.status === 403
                ? 'You do not have permission to view franchises.'
                : error.response?.status === 401
                  ? 'Your session ended. Sign in again.'
                  : 'Unable to load franchises. Please try again.'
    } finally {
        if (listRequest === request) loading.value = false
    }
}

watch(search, () => {
    clearTimeout(searchTimer)
    listRequest?.abort()
    searchTimer = setTimeout(() => loadFranchises(), 300)
})
watch(status, () => loadFranchises())
watch(
    () => props.franchises,
    value => {
        franchises.value = value
    },
)
watch(
    () => props.filters,
    value => {
        search.value = value.search ?? ''
        status.value = value.status ?? ''
    },
)
onBeforeUnmount(() => {
    clearTimeout(searchTimer)
    listRequest?.abort()
})

const assignVehicleOpen = ref(false)
const vehicleFranchise = ref(null)
function openVehicleAssignment(franchise) {
    vehicleFranchise.value = franchise
    assignVehicleOpen.value = true
}
function vehicleAssigned() {
    notice.value = 'Vehicle assigned.'
    loadFranchises(franchises.value.current_page)
}

const createOpen = ref(false)
function franchiseCreated() {
    notice.value = 'Franchise created.'
    loadFranchises()
}

const editDialog = ref(null)
const selected = ref(null)
const saving = ref(false)
const errors = ref({})
const saveError = ref('')
const notice = ref('')
const editForm = reactive({ franchise_number: '', ttfo_number: '', status: 'active', date_issued: '', expiration_date: '' })

function openEdit(franchise) {
    selected.value = franchise
    Object.assign(editForm, {
        franchise_number: franchise.franchise_number,
        ttfo_number: franchise.ttfo_number ?? '',
        status: franchise.recorded_status ?? franchise.status,
        date_issued: franchise.date_issued?.slice(0, 10) ?? '',
        expiration_date: franchise.expiration_date?.slice(0, 10) ?? '',
    })
    errors.value = {}
    saveError.value = ''
    editDialog.value.showModal()
}

function closeEdit() {
    if (!saving.value) editDialog.value.close()
}

async function saveEdit() {
    if (saving.value) return
    saving.value = true
    errors.value = {}
    saveError.value = ''
    try {
        await http.post(route('franchise.update', selected.value.id), {
            ...editForm,
            franchise_number: editForm.franchise_number.trim(),
            ttfo_number: editForm.ttfo_number.trim() || null,
            date_issued: editForm.date_issued || null,
            expiration_date: editForm.expiration_date || null,
        })
        editDialog.value.close()
        notice.value = 'Franchise updated.'
        await loadFranchises(franchises.value.current_page)
    } catch (error) {
        if (error.response?.status === 422) {
            errors.value = Object.fromEntries(
                Object.entries(error.response.data.errors ?? {}).map(([field, messages]) => [field, messages[0]]),
            )
        } else {
            saveError.value =
                error.response?.status === 403
                    ? 'You do not have permission to edit franchises.'
                    : 'Unable to save. Refresh the page and try again.'
        }
    } finally {
        saving.value = false
    }
}

const franchiseView = ref(null)
</script>

<template>
    <AuthenticatedLayout>
        <Head title="Franchises" />

        <div class="admin-page">
            <div class="flex w-full min-w-0 flex-1 flex-col gap-5">
                <!-- Status Notice Banner -->
                <div
                    v-if="notice"
                    role="status"
                    class="flex items-center justify-between gap-3 rounded-xl border border-emerald-200/80 bg-emerald-50/90 px-4 py-3 text-sm font-medium text-emerald-900 shadow-xs"
                >
                    <div class="flex items-center gap-2.5">
                        <CheckCircle2 aria-hidden="true" class="h-4 w-4 shrink-0 text-emerald-600" />
                        <span>{{ notice }}</span>
                    </div>
                    <button
                        type="button"
                        aria-label="Dismiss notice"
                        class="rounded-lg p-1 text-emerald-700 transition-colors hover:bg-emerald-100"
                        @click="notice = ''"
                    >
                        <X class="h-4 w-4" />
                    </button>
                </div>

                <!-- Error Banner -->
                <div
                    v-if="loadError"
                    role="alert"
                    class="flex items-center justify-between gap-3 rounded-xl border border-rose-200/80 bg-rose-50/90 px-4 py-3 text-sm font-medium text-rose-900 shadow-xs"
                >
                    <div class="flex items-center gap-2.5">
                        <AlertCircle aria-hidden="true" class="h-4 w-4 shrink-0 text-rose-600" />
                        <span>{{ loadError }}</span>
                    </div>
                    <button
                        type="button"
                        class="shrink-0 rounded-lg bg-white px-3 py-1 text-xs font-semibold text-rose-800 shadow-2xs ring-1 ring-inset ring-rose-300 transition-colors hover:bg-rose-50"
                        @click="loadFranchises()"
                    >
                        Retry
                    </button>
                </div>

                <!-- Main Workspace Card -->
                <div class="admin-panel">
                    <!-- Top Header & Controls -->
                    <div class="admin-panel-header space-y-4">
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <AdminPageHeading title="Franchises" :icon="FileText" :count="franchises.total">
                                Browse franchise records, current owners, and validity dates.
                            </AdminPageHeading>

                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                                <!-- Search Bar -->
                                <div class="relative flex-1 sm:w-72">
                                    <Search
                                        aria-hidden="true"
                                        class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-brand-700"
                                    />
                                    <input
                                        v-model="search"
                                        type="search"
                                        aria-label="Search franchise number or current owner"
                                        maxlength="255"
                                        placeholder="Franchise # or owner..."
                                        class="admin-search pr-9"
                                    />
                                    <Loader2
                                        v-if="loading"
                                        aria-hidden="true"
                                        class="absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 animate-spin text-brand-700"
                                    />
                                    <button
                                        v-else-if="search"
                                        type="button"
                                        aria-label="Clear search"
                                        class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded-md p-0.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                                        @click="search = ''"
                                    >
                                        <X class="h-3.5 w-3.5" />
                                    </button>
                                </div>

                                <!-- Primary CTA -->
                                <button
                                    type="button"
                                    class="admin-primary-button"
                                    @click="createOpen = true"
                                >
                                    <Plus class="h-4 w-4" />
                                    Add Franchise
                                </button>
                            </div>
                        </div>

                        <!-- Status Filter Pills -->
                        <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                            <div role="group" aria-label="Filter by status" class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="option in statusOptions"
                                    :key="option.value"
                                    type="button"
                                    :aria-pressed="status === option.value"
                                    class="rounded-full px-3 py-1 text-xs font-semibold transition-all"
                                    :class="
                                        status === option.value
                                            ? 'bg-brand-900 text-white shadow-2xs'
                                            : 'bg-brand-100/60 text-brand-900/80 hover:bg-brand-100 hover:text-brand-900'
                                    "
                                    @click="status = option.value"
                                >
                                    {{ option.label }}
                                </button>
                            </div>

                            <p v-if="loading" role="status" class="text-xs font-medium text-brand-700">
                                Updating records…
                            </p>
                        </div>
                    </div>

                    <!-- Data Table -->
                    <div class="overflow-x-auto" :aria-busy="loading">
                        <table class="w-full min-w-[850px] text-left text-sm">
                            <thead class="admin-table-head">
                                <tr>
                                    <th scope="col" class="px-5 py-3.5">#</th>
                                    <th scope="col" class="px-5 py-3.5">Franchise number</th>
                                    <th scope="col" class="px-5 py-3.5">Current owner</th>
                                    <th scope="col" class="px-5 py-3.5">Status</th>
                                    <th scope="col" class="px-5 py-3.5">Date issued</th>
                                    <th scope="col" class="px-5 py-3.5">Expiration date</th>
                                    <th scope="col" class="px-5 py-3.5 text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="admin-table-body"
                                :class="{ 'opacity-60': loading }"
                            >
                                <tr
                                    v-for="(franchise, index) in franchises.data"
                                    :key="franchise.id"
                                    class="group transition-colors hover:bg-brand-100/30"
                                >
                                    <td class="px-5 py-4 font-mono text-xs text-slate-400">
                                        {{ franchises.from + index }}
                                    </td>
                                    <td class="px-5 py-4">
                                        <p class="font-mono text-sm font-bold tracking-tight text-slate-900">
                                            {{ franchise.franchise_number }}
                                        </p>
                                        <p
                                            v-if="franchise.liner"
                                            class="relative mt-1 inline-flex max-w-[16rem] items-center rounded-md bg-slate-100/80 px-2 py-0.5 text-xs font-medium text-slate-600 break-words"
                                        >
                                            <span class="sr-only">Liner </span>{{ franchise.liner.name }}
                                        </p>
                                    </td>
                                    <td class="px-5 py-4">
                                        <div v-if="franchise.ownerships.length" class="space-y-0.5 font-medium text-slate-800">
                                            <p v-for="ownership in franchise.ownerships" :key="ownership.id">
                                                {{ ownerName(ownership.owner) || 'Unknown owner' }}
                                            </p>
                                        </div>
                                        <span v-else class="text-xs italic text-slate-400">No current owner</span>
                                    </td>
                                    <td class="px-5 py-4">
                                        <span
                                            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset"
                                            :class="(statusConfig[franchise.status] ?? statusConfig.unavailable).badge"
                                        >
                                            <span
                                                class="h-1.5 w-1.5 rounded-full"
                                                :class="(statusConfig[franchise.status] ?? statusConfig.unavailable).dot"
                                            ></span>
                                            {{ statusLabel(franchise.status) }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-4 text-xs font-medium text-slate-600">
                                        {{ formatDate(franchise.date_issued) }}
                                    </td>
                                    <td class="px-5 py-4 text-xs font-medium text-slate-600">
                                        {{ formatDate(franchise.expiration_date) }}
                                    </td>
                                    <td class="px-5 py-4">
                                        <div class="flex items-center justify-center gap-1.5">
                                            <button
                                                type="button"
                                                title="View franchise"
                                                :aria-label="`View ${franchise.franchise_number}`"
                                                class="rounded-xl border border-slate-200/80 bg-white p-2 text-slate-600 shadow-2xs transition-all hover:border-brand-300 hover:bg-brand-100/60 hover:text-brand-900"
                                                @click="franchiseView.show(franchise)"
                                            >
                                                <Eye aria-hidden="true" class="h-4 w-4" />
                                            </button>
                                            <button v-if="canEditFranchise" type="button" title="Edit franchise" :aria-label="`Edit ${franchise.franchise_number}`" class="rounded-xl border border-brand-300/60 bg-brand-100/50 p-2 text-brand-900 transition-all hover:bg-brand-300/40" @click="openEdit(franchise)"><Pencil aria-hidden="true" class="h-4 w-4" /></button>
                                            <!-- <button type="button" title="Assign vehicle" :aria-label="`Assign vehicle to ${franchise.franchise_number}`" class="rounded-xl border border-teal-200/80 bg-teal-50/70 p-2 text-teal-700 transition-all hover:bg-teal-100" @click="openVehicleAssignment(franchise)"><Car aria-hidden="true" class="h-4 w-4" /></button> -->
                                            <Link
                                                :href="route('transactions.index', { create: 1, franchise: franchise.transaction_reference })"
                                                title="Add transaction"
                                                :aria-label="`Add transaction for ${franchise.franchise_number}`"
                                                class="rounded-xl border border-violet-200/80 bg-violet-50/70 p-2 text-violet-700 shadow-2xs transition-all hover:border-violet-300 hover:bg-violet-100"
                                            >
                                                <ArrowLeftRight aria-hidden="true" class="h-4 w-4" />
                                            </Link>
                                        </div>
                                    </td>
                                </tr>

                                <!-- Empty State -->
                                <tr v-if="!franchises.data.length">
                                    <td colspan="7" class="px-5 py-16 text-center">
                                        <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-100 text-brand-700">
                                            <FileText class="h-6 w-6" />
                                        </div>
                                        <p class="text-sm font-semibold text-slate-800">No franchises found</p>
                                        <p class="mt-1 text-xs text-slate-500">
                                            {{ search || status ? 'Try adjusting your search or status filter.' : 'Franchise records will appear here once created.' }}
                                        </p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination Footer -->
                    <div class="admin-pagination">
                        <p class="text-xs font-medium text-slate-500">
                            Showing <span class="font-semibold text-slate-700">{{ franchises.from ?? 0 }}</span> to
                            <span class="font-semibold text-slate-700">{{ franchises.to ?? 0 }}</span> of
                            <span class="font-semibold text-slate-700">{{ franchises.total }}</span> franchises
                        </p>
                        <nav aria-label="Franchise pagination">
                            <button
                                type="button"
                                :disabled="loading || !franchises.prev_page_url"
                                aria-label="Previous page"
                                class="admin-page-button"
                                @click="loadFranchises(franchises.current_page - 1)"
                            >
                                <ChevronLeft class="h-4 w-4" />
                                Prev
                            </button>
                            <span class="rounded-lg bg-brand-100/70 px-3 py-1.5 tabular-nums">
                                Page {{ franchises.current_page }} of {{ franchises.last_page }}
                            </span>
                            <button
                                type="button"
                                :disabled="loading || !franchises.next_page_url"
                                aria-label="Next page"
                                class="admin-page-button"
                                @click="loadFranchises(franchises.current_page + 1)"
                            >
                                Next
                                <ChevronRight class="h-4 w-4" />
                            </button>
                        </nav>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit Franchise Modal -->
        <dialog
            ref="editDialog"
            aria-labelledby="edit-franchise-title"
            class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl border border-brand-300/50 bg-white p-0 shadow-2xl ring-1 ring-slate-950/5 backdrop:bg-slate-950/60 backdrop:backdrop-blur-xs"
            @cancel.prevent="closeEdit"
        >
            <form @submit.prevent="saveEdit">
                <div class="flex items-center justify-between border-b border-brand-100 px-6 py-4">
                    <div class="flex items-center gap-2.5">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-brand-100 text-brand-900">
                            <Pencil class="h-4 w-4" />
                        </span>
                        <h2 id="edit-franchise-title" class="text-base font-bold text-brand-900">Edit Franchise</h2>
                    </div>
                    <button
                        type="button"
                        aria-label="Close edit dialog"
                        :disabled="saving"
                        class="rounded-xl p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-700"
                        @click="closeEdit"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <div class="space-y-4 p-6">
                    <p
                        v-if="saveError"
                        role="alert"
                        class="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-700"
                    >
                        {{ saveError }}
                    </p>

                    <div>
                        <label for="edit-franchise-number" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-600">
                            Franchise number
                        </label>
                        <input
                            v-uppercase
                            id="edit-franchise-number"
                            v-model="editForm.franchise_number"
                            required
                            maxlength="50"
                            :disabled="saving"
                            :aria-invalid="!!errors.franchise_number"
                            class="w-full rounded-xl border border-brand-300 px-3.5 py-2.5 font-mono text-sm text-slate-800 transition-all focus:border-brand-700 focus:outline-none focus:ring-3 focus:ring-brand-300/40"
                        />
                        <p v-if="errors.franchise_number" role="alert" class="mt-1 text-xs font-medium text-rose-600">
                            {{ errors.franchise_number }}
                        </p>
                    </div>

                    <div>
                        <label for="edit-franchise-ttfo" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-600">TTFO No.</label>
                        <input id="edit-franchise-ttfo" v-model="editForm.ttfo_number" type="text" maxlength="50" :disabled="saving" :aria-invalid="!!errors.ttfo_number" aria-describedby="edit-franchise-ttfo-error" class="w-full rounded-xl border border-brand-300 px-3.5 py-2.5 font-mono text-sm text-slate-800 focus:border-brand-700 focus:outline-none focus:ring-3 focus:ring-brand-300/40" />
                        <p id="edit-franchise-ttfo-error" role="alert" class="mt-1 text-xs font-medium text-rose-600">{{ errors.ttfo_number }}</p>
                    </div>

                    <div>
                        <label for="edit-franchise-status" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-600">
                            Status
                        </label>
                        <select
                            id="edit-franchise-status"
                            v-model="editForm.status"
                            :disabled="saving"
                            aria-describedby="edit-franchise-status-help"
                            class="w-full rounded-xl border border-brand-300 bg-white px-3.5 py-2.5 text-sm text-slate-800 transition-all focus:border-brand-700 focus:outline-none focus:ring-3 focus:ring-brand-300/40"
                        >
                            <option v-for="value in ['active', 'expired', 'suspended', 'unavailable']" :key="value" :value="value">
                                {{ statusLabel(value) }}
                            </option>
                        </select>
                        <p id="edit-franchise-status-help" class="mt-1.5 text-xs text-slate-500">
                            Active franchises show as Expired after their expiration date.
                        </p>
                        <p v-if="errors.status" role="alert" class="mt-1 text-xs font-medium text-rose-600">
                            {{ errors.status }}
                        </p>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div v-for="field in ['date_issued', 'expiration_date']" :key="field">
                            <label :for="`edit-${field}`" class="mb-1.5 block text-xs font-semibold uppercase tracking-wider text-slate-600">
                                {{ field === 'date_issued' ? 'Date issued' : 'Expiration date' }}
                            </label>
                            <input
                                :id="`edit-${field}`"
                                v-model="editForm[field]"
                                type="date"
                                :disabled="saving"
                                :aria-invalid="!!errors[field]"
                                :min="field === 'expiration_date' ? editForm.date_issued : undefined"
                                class="w-full rounded-xl border border-brand-300 px-3 py-2 text-sm text-slate-800 transition-all focus:border-brand-700 focus:outline-none focus:ring-3 focus:ring-brand-300/40"
                            />
                            <p v-if="errors[field]" role="alert" class="mt-1 text-xs font-medium text-rose-600">
                                {{ errors[field] }}
                            </p>
                        </div>
                    </div>
                </div>

                <div class="flex justify-end gap-2.5 border-t border-brand-100 bg-slate-50/60 px-6 py-4">
                    <button
                        type="button"
                        :disabled="saving"
                        class="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 disabled:opacity-50"
                        @click="closeEdit"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        :disabled="saving"
                        class="rounded-xl bg-brand-700 px-4 py-2 text-sm font-semibold text-white shadow-2xs transition-colors hover:bg-brand-900 disabled:opacity-50"
                    >
                        {{ saving ? 'Saving...' : 'Save changes' }}
                    </button>
                </div>
            </form>
        </dialog>

        <ViewFranchise ref="franchiseView" @owner-updated="loadFranchises(franchises.current_page)" />
        <AssignVehicle v-model:open="assignVehicleOpen" :franchise="vehicleFranchise" @assigned="vehicleAssigned" />
        <CreateFranchise v-model:open="createOpen" @created="franchiseCreated" />
    </AuthenticatedLayout>
</template>
