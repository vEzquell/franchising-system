<script setup>
import { inject, onBeforeUnmount, ref } from 'vue'
import {
    AlertCircle,
    Calendar,
    Car,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    FileText,
    Hash,
    History,
    MapPin,
    Paperclip,
    Pencil,
    Phone,
    Route,
    UserRound,
    X,
} from 'lucide-vue-next'
import { formatOwnerName } from '@/lib/formatOwnerName'
import http from '@/lib/http'
import EditFranchiseSection from './EditFranchiseSection.vue'
import OwnerDocuments from './OwnerDocuments.vue'
import SupportingDocuments from './SupportingDocuments.vue'

const emit = defineEmits(['owner-updated'])
const route = inject('route')
const dialog = ref(null)
const sectionEditor = ref(null)
const selected = ref(null)
const details = ref(null)
const detailsError = ref('')
const updateNotice = ref('')
const historyOpen = ref(false)
const history = ref(null)
const requestedHistoryPage = ref(1)
const historyLoading = ref(false)
const historyError = ref('')
const expandedOwnership = ref(null)
let detailsRequest
let historyRequest

const dateFormat = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium' })
function formatDate(value) {
    return value ? dateFormat.format(new Date(`${value.slice(0, 10)}T00:00:00`)) : 'Not recorded'
}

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

async function loadDetails() {
    detailsRequest?.abort()
    const request = new AbortController()
    detailsRequest = request
    detailsError.value = ''
    try {
        const { data } = await http.get(route('franchise.details', selected.value.transaction_reference), { signal: request.signal })
        if (!request.signal.aborted) details.value = data
    } catch (error) {
        if (request.signal.aborted) return
        detailsError.value = error.response?.status === 403
            ? 'You do not have permission to view this franchise.'
            : 'Unable to load franchise details.'
    }
}

async function loadHistory(page = 1) {
    historyRequest?.abort()
    const request = new AbortController()
    historyRequest = request
    requestedHistoryPage.value = page
    historyLoading.value = true
    historyError.value = ''
    expandedOwnership.value = null
    try {
        const { data } = await http.get(route('franchise.details.ownerships', selected.value.transaction_reference), {
            params: { page },
            signal: request.signal,
        })
        if (!request.signal.aborted) history.value = data.ownerships
    } catch (error) {
        if (request.signal.aborted) return
        historyError.value = error.response?.status === 403
            ? 'You do not have permission to view ownership history.'
            : 'Unable to load ownership history.'
    } finally {
        if (!request.signal.aborted) historyLoading.value = false
    }
}

function toggleHistory() {
    historyOpen.value = !historyOpen.value
    if (historyOpen.value && !history.value) {
        loadHistory()
    } else if (!historyOpen.value) {
        expandedOwnership.value = null
        historyRequest?.abort()
        historyLoading.value = false
    }
}

function show(franchise) {
    selected.value = franchise
    dialog.value.showModal()
    loadDetails()
}

function openEditor(section, record) {
    updateNotice.value = ''
    sectionEditor.value.show(section, record, selected.value.transaction_reference)
}

function sectionSaved(section, id, updated) {
    const records = section === 'owner' ? details.value.current_ownerships : details.value.vehicles
    const record = records.find(item => item.id === id)
    Object.assign(record, updated)
    updateNotice.value = section === 'owner' ? 'Owner details updated.' : 'Vehicle details updated.'
    if (section === 'owner') emit('owner-updated')
}

function close() {
    dialog.value.close()
    detailsRequest?.abort()
    historyRequest?.abort()
    selected.value = null
    details.value = null
    updateNotice.value = ''
    history.value = null
    historyOpen.value = false
    historyLoading.value = false
    expandedOwnership.value = null
}

defineExpose({ show })
onBeforeUnmount(() => {
    detailsRequest?.abort()
    historyRequest?.abort()
})
</script>

<template>
    <dialog
        ref="dialog"
        aria-labelledby="view-franchise-title"
        class="fixed inset-0 m-auto max-h-[calc(100dvh-1rem)] w-[calc(100%-1rem)] max-w-5xl overflow-y-auto rounded-2xl border border-slate-200/80 bg-slate-50/95 p-0 text-slate-900 shadow-2xl ring-1 ring-slate-950/5 backdrop:bg-slate-950/60 backdrop:backdrop-blur-xs sm:max-h-[calc(100dvh-3rem)] sm:w-[calc(100%-3rem)]"
        @cancel.prevent="close"
    >
        <!-- Sticky Glass Header -->
        <header class="sticky top-0 z-20 flex items-center justify-between gap-4 border-b border-slate-200/80 bg-white/90 px-4 py-4 backdrop-blur-md sm:px-7 sm:py-5">
            <div class="flex min-w-0 items-center gap-3.5">
                <div class="hidden h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-50 to-brand-100/80 text-brand-900 ring-1 ring-inset ring-brand-600/15 sm:flex">
                    <FileText aria-hidden="true" class="h-5 w-5" />
                </div>
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Franchise Record</p>
                    </div>
                    <h2 id="view-franchise-title" class="mt-0.5 break-words font-mono text-xl font-bold tracking-tight text-slate-900 sm:text-2xl">
                        {{ details?.franchise.franchise_number ?? selected?.franchise_number }}
                    </h2>
                    <p v-if="details?.franchise.ttfo_number" class="mt-1 break-words text-sm text-slate-600">TTFO No. {{ details.franchise.ttfo_number }}</p>
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2.5 sm:gap-3">
                <div
                    v-if="details"
                    class="flex items-center gap-2 rounded-full bg-brand-50/90 px-3 py-1.5 text-brand-900 ring-1 ring-inset ring-brand-700/15"
                >
                    <UserRound aria-hidden="true" class="h-3.5 w-3.5" />
                    <span class="text-sm font-bold tabular-nums">{{ details.owner_count }}</span>
                    <span class="text-xs font-medium">{{ details.owner_count === 1 ? 'Owner' : 'Owners' }}</span>
                </div>
                <button
                    type="button"
                    autofocus
                    aria-label="Close franchise details"
                    class="rounded-xl p-2 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-700 focus-visible:outline-2 focus-visible:outline-brand-600"
                    @click="close"
                >
                    <X aria-hidden="true" class="h-5 w-5" />
                </button>
            </div>
        </header>

        <!-- Loaded Body -->
        <div v-if="details" class="space-y-6 p-4 sm:p-7">
            <!-- Key Metadata Strip -->
            <dl class="grid grid-cols-2 divide-y divide-slate-100 rounded-2xl border border-slate-200/80 bg-white shadow-xs sm:grid-cols-4 sm:divide-x sm:divide-y-0">
                <div class="p-4 sm:px-5">
                    <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Status</dt>
                    <dd class="mt-2">
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize ring-1 ring-inset"
                            :class="(statusConfig[details.franchise.status] ?? statusConfig.unavailable).badge"
                        >
                            <span
                                class="h-1.5 w-1.5 rounded-full"
                                :class="(statusConfig[details.franchise.status] ?? statusConfig.unavailable).dot"
                            ></span>
                            {{ details.franchise.status || 'Unknown' }}
                        </span>
                    </dd>
                </div>

                <div class="p-4 sm:px-5">
                    <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                        <Calendar aria-hidden="true" class="h-3.5 w-3.5 text-slate-400" />
                        Date issued
                    </dt>
                    <dd class="mt-2 text-sm font-semibold text-slate-800">{{ formatDate(details.franchise.date_issued) }}</dd>
                </div>

                <div class="p-4 sm:px-5">
                    <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                        <Calendar aria-hidden="true" class="h-3.5 w-3.5 text-slate-400" />
                        Expiration date
                    </dt>
                    <dd class="mt-2 text-sm font-semibold text-slate-800">{{ formatDate(details.franchise.expiration_date) }}</dd>
                </div>

                <div class="p-4 sm:px-5">
                    <dt class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                        <Route aria-hidden="true" class="h-3.5 w-3.5 text-slate-400" />
                        Liner
                    </dt>
                    <dd class="mt-2 break-words text-sm font-semibold text-slate-800">
                        {{ details.franchise.liner?.name || 'No liner linked' }}
                    </dd>
                    <dd v-if="details.franchise.liner?.route" class="mt-0.5 break-words text-xs text-slate-500">
                        {{ details.franchise.liner.route }}
                    </dd>
                </div>
            </dl>

            <!-- Owner & Vehicle Bento Grid -->
            <p v-if="updateNotice" role="status" class="rounded-xl border border-emerald-100 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ updateNotice }}</p>
            <div class="grid gap-5 md:grid-cols-2">
                <!-- Current Owner Card -->
                <section aria-labelledby="franchise-current-owner-title" class="flex min-w-0 flex-col rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs sm:p-6">
                    <div class="flex items-center gap-2.5 border-b border-slate-100 pb-3.5">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-brand-50 text-brand-900">
                            <UserRound aria-hidden="true" class="h-4 w-4" />
                        </span>
                        <h3 id="franchise-current-owner-title" class="text-sm font-bold tracking-tight text-slate-900">
                            Current owner
                        </h3>
                    </div>

                    <div v-if="details.current_ownerships.length" class="mt-4 flex-1 divide-y divide-slate-100">
                        <div v-for="ownership in details.current_ownerships" :key="ownership.id" class="py-3.5 first:pt-0 last:pb-0">
                            <div class="flex items-start justify-between gap-3">
                                <p class="min-w-0 break-words text-lg font-bold tracking-tight text-slate-900">
                                    {{ formatOwnerName(ownership.owner) || 'Unknown owner' }}
                                </p>
                                <button
                                    v-if="details.can_edit_owner && ownership.owner"
                                    type="button"
                                    aria-label="Edit current owner"
                                    class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-brand-100 bg-brand-50 px-2.5 py-1.5 text-xs font-semibold text-brand-900 hover:bg-brand-100 focus-visible:outline-2 focus-visible:outline-brand-600"
                                    @click="openEditor('owner', ownership)"
                                >
                                    <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                                </button>
                            </div>
                            <dl class="mt-3.5 space-y-3 text-sm">
                                <div v-if="ownership.owner && 'address' in ownership.owner" class="flex items-start gap-2.5">
                                    <MapPin aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
                                    <div class="min-w-0">
                                        <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Address</dt>
                                        <dd class="mt-0.5 break-words text-slate-700">{{ ownership.owner.address || 'Not recorded' }}</dd>
                                    </div>
                                </div>

                                <div v-if="ownership.owner && 'contact_number' in ownership.owner" class="flex items-start gap-2.5">
                                    <Phone aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
                                    <div class="min-w-0">
                                        <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Contact number</dt>
                                        <dd class="mt-0.5 break-words font-medium text-slate-700">{{ ownership.owner.contact_number || 'Not recorded' }}</dd>
                                    </div>
                                </div>

                                <div class="flex items-start gap-2.5">
                                    <Calendar aria-hidden="true" class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
                                    <div class="min-w-0">
                                        <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Owner since</dt>
                                        <dd class="mt-0.5 text-slate-700">{{ formatDate(ownership.started_at) }}</dd>
                                    </div>
                                </div>
                            </dl>
                        </div>
                    </div>
                    <p v-else class="mt-4 text-sm text-slate-500">No current owner assigned.</p>
                </section>

                <!-- Current Vehicle Card -->
                <section aria-labelledby="franchise-current-vehicle-title" class="flex min-w-0 flex-col rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs sm:p-6">
                    <div class="flex items-center gap-2.5 border-b border-slate-100 pb-3.5">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-brand-50 text-brand-900">
                            <Car aria-hidden="true" class="h-4 w-4" />
                        </span>
                        <h3 id="franchise-current-vehicle-title" class="text-sm font-bold tracking-tight text-slate-900">
                            Current vehicle
                        </h3>
                    </div>

                    <div v-if="details.vehicles.length" class="mt-4 flex-1 divide-y divide-slate-100">
                        <div v-for="vehicle in details.vehicles" :key="vehicle.id" class="py-3.5 first:pt-0 last:pb-0">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="break-words text-lg font-bold tracking-tight text-slate-900">
                                    {{ vehicle.make_type || 'Vehicle' }}
                                </p>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span
                                        v-if="vehicle.plate_number"
                                        class="inline-flex items-center rounded-md bg-slate-100 px-2.5 py-1 font-mono text-xs font-bold tracking-wide text-slate-800 ring-1 ring-inset ring-slate-300/80"
                                    >
                                        {{ vehicle.plate_number }}
                                    </span>
                                    <button
                                        v-if="details.can_update_vehicle"
                                        type="button"
                                        aria-label="Edit current vehicle"
                                        class="inline-flex items-center gap-1.5 rounded-lg border border-brand-100 bg-brand-50 px-2.5 py-1.5 text-xs font-semibold text-brand-900 hover:bg-brand-100 focus-visible:outline-2 focus-visible:outline-brand-600"
                                        @click="openEditor('vehicle', vehicle)"
                                    >
                                        <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                                    </button>
                                </div>
                            </div>

                            <dl class="mt-3.5 grid gap-3 text-sm sm:grid-cols-2">
                                <div class="rounded-xl bg-slate-50/80 p-3 ring-1 ring-inset ring-slate-200/60">
                                    <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Plate number</dt>
                                    <dd class="mt-1 break-words font-mono text-xs font-semibold text-slate-800">
                                        {{ vehicle.plate_number || 'Not recorded' }}
                                    </dd>
                                </div>

                                <div class="rounded-xl bg-slate-50/80 p-3 ring-1 ring-inset ring-slate-200/60">
                                    <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Motor number</dt>
                                    <dd class="mt-1 break-words font-mono text-xs font-semibold text-slate-800">
                                        {{ vehicle.motor_number || 'Not recorded' }}
                                    </dd>
                                </div>

                                <div class="rounded-xl bg-slate-50/80 p-3 ring-1 ring-inset ring-slate-200/60 sm:col-span-2">
                                    <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Chassis number</dt>
                                    <dd class="mt-1 break-words font-mono text-xs font-semibold text-slate-800">
                                        {{ vehicle.chassis_number || 'Not recorded' }}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    </div>
                    <p v-else class="mt-4 text-sm text-slate-500">No vehicle assigned.</p>
                </section>
            </div>

            <SupportingDocuments v-if="details.can_view_supporting_documents" :key="selected.transaction_reference" :franchise-reference="selected.transaction_reference" />

            <!-- Ownership Documents & History -->
            <template v-if="details.can_view_ownerships">
                <section aria-labelledby="franchise-current-attachments-title" class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
                    <div class="flex items-center gap-2.5 border-b border-slate-100 px-5 py-3.5 sm:px-6">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-brand-50 text-brand-900">
                            <Paperclip aria-hidden="true" class="h-4 w-4" />
                        </span>
                        <h3 id="franchise-current-attachments-title" class="text-sm font-bold tracking-tight text-slate-900">
                            Current owner attachments
                        </h3>
                    </div>
                    <div v-if="details.current_ownerships.length" class="divide-y divide-slate-100">
                        <OwnerDocuments
                            v-for="ownership in details.current_ownerships"
                            :key="ownership.id"
                            :ownership="ownership"
                            :default-attachment-id="details.default_attachment_id"
                        />
                    </div>
                    <p v-else class="p-5 text-sm text-slate-500 sm:p-6">No current owner attachments.</p>
                </section>

                <!-- Past Owners Divider Toggle -->
                <div class="relative flex items-center py-1">
                    <div class="flex-grow border-t border-slate-200/80"></div>
                    <button
                        type="button"
                        :aria-expanded="historyOpen"
                        aria-controls="franchise-past-owners"
                        class="mx-3 inline-flex items-center gap-2 rounded-full border border-brand-200/80 bg-white px-4 py-2 text-xs font-semibold text-brand-900 shadow-xs transition-all hover:border-brand-300 hover:bg-brand-50/70 focus-visible:outline-2 focus-visible:outline-brand-600"
                        @click="toggleHistory"
                    >
                        <History aria-hidden="true" class="h-3.5 w-3.5" />
                        {{ historyOpen ? 'Hide past owners' : 'Show past owners' }}
                        <ChevronDown
                            aria-hidden="true"
                            class="h-3.5 w-3.5 transition-transform duration-200"
                            :class="{ 'rotate-180': historyOpen }"
                        />
                    </button>
                    <div class="flex-grow border-t border-slate-200/80"></div>
                </div>

                <!-- Past Owners Accordion -->
                <section
                    id="franchise-past-owners"
                    v-show="historyOpen"
                    aria-labelledby="franchise-past-owners-title"
                    class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs"
                >
                    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5 sm:px-6">
                        <div class="flex items-center gap-2.5">
                            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-slate-100 text-slate-600">
                                <History aria-hidden="true" class="h-4 w-4" />
                            </span>
                            <h3 id="franchise-past-owners-title" class="text-sm font-bold tracking-tight text-slate-900">
                                Past owners
                            </h3>
                        </div>
                    </div>

                    <div v-if="historyLoading" role="status" class="space-y-3 p-5 sm:p-6">
                        <div class="h-12 animate-pulse rounded-xl bg-slate-100"></div>
                        <div class="h-12 animate-pulse rounded-xl bg-slate-100"></div>
                    </div>

                    <p v-else-if="historyError" role="alert" class="flex items-center gap-2 p-5 text-sm text-rose-700 sm:p-6">
                        <AlertCircle aria-hidden="true" class="h-4 w-4 shrink-0" />
                        <span>{{ historyError }}</span>
                        <button type="button" class="font-semibold underline hover:text-rose-900" @click="loadHistory(requestedHistoryPage)">
                            Retry
                        </button>
                    </p>

                    <template v-else-if="history">
                        <ul v-if="history.data.length" class="divide-y divide-slate-100">
                            <li v-for="ownership in history.data" :key="ownership.id">
                                <button
                                    type="button"
                                    :aria-expanded="expandedOwnership === ownership.id"
                                    class="group flex w-full items-center justify-between gap-4 px-5 py-3.5 text-left transition-colors hover:bg-slate-50/90 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-600 sm:px-6"
                                    @click="expandedOwnership = expandedOwnership === ownership.id ? null : ownership.id"
                                >
                                    <span class="flex min-w-0 items-start gap-3">
                                        <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-slate-300 transition-colors group-hover:bg-brand-900"></span>
                                        <span class="min-w-0">
                                            <span class="block break-words text-sm font-semibold text-slate-900">
                                                {{ formatOwnerName(ownership.owner) || 'Unknown owner' }}
                                            </span>
                                            <span class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
                                                <span>{{ formatDate(ownership.started_at) }} – {{ formatDate(ownership.ended_at) }}</span>
                                                <span
                                                    v-if="ownership.reference_only"
                                                    class="inline-flex items-center rounded-md bg-slate-100 px-1.5 py-0.5 text-[11px] font-medium text-slate-600"
                                                >
                                                    Reference record
                                                </span>
                                            </span>
                                        </span>
                                    </span>

                                    <span class="flex shrink-0 items-center gap-1.5 rounded-lg bg-brand-50/70 px-2.5 py-1 text-xs font-semibold text-brand-900 transition-colors group-hover:bg-brand-100/80">
                                        Attachments
                                        <ChevronDown
                                            aria-hidden="true"
                                            class="h-3.5 w-3.5 transition-transform duration-200"
                                            :class="{ 'rotate-180': expandedOwnership === ownership.id }"
                                        />
                                    </span>
                                </button>

                                <div v-if="expandedOwnership === ownership.id" class="border-t border-slate-100 bg-slate-50/70">
                                    <OwnerDocuments :ownership="ownership" />
                                </div>
                            </li>
                        </ul>
                        <p v-else class="p-5 text-sm text-slate-500 sm:p-6">No past ownership records.</p>

                        <nav
                            v-if="history.prev_page_url || history.next_page_url"
                            aria-label="Ownership history pages"
                            class="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/50 px-5 py-3 text-xs sm:px-6"
                        >
                            <button
                                type="button"
                                :disabled="!history.prev_page_url"
                                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 font-semibold text-brand-900 shadow-2xs transition-colors hover:bg-brand-50 disabled:pointer-events-none disabled:opacity-40"
                                @click="loadHistory(history.current_page - 1)"
                            >
                                <ChevronLeft aria-hidden="true" class="h-3.5 w-3.5" />
                                Previous
                            </button>
                            <span class="font-medium text-slate-500">Page {{ history.current_page }}</span>
                            <button
                                type="button"
                                :disabled="!history.next_page_url"
                                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 font-semibold text-brand-900 shadow-2xs transition-colors hover:bg-brand-50 disabled:pointer-events-none disabled:opacity-40"
                                @click="loadHistory(history.current_page + 1)"
                            >
                                Next
                                <ChevronRight aria-hidden="true" class="h-3.5 w-3.5" />
                            </button>
                        </nav>
                    </template>
                </section>
            </template>
        </div>

        <!-- Error State -->
        <div v-else-if="detailsError" role="alert" class="m-4 flex items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50/80 p-4 text-sm text-rose-800 sm:m-7">
            <div class="flex items-center gap-2.5">
                <AlertCircle aria-hidden="true" class="h-5 w-5 shrink-0 text-rose-600" />
                <span>{{ detailsError }}</span>
            </div>
            <button
                type="button"
                class="shrink-0 rounded-lg bg-white px-3 py-1.5 text-xs font-semibold text-rose-800 shadow-2xs ring-1 ring-inset ring-rose-300 hover:bg-rose-50"
                @click="loadDetails"
            >
                Retry
            </button>
        </div>

        <!-- Skeleton Loading State -->
        <div v-else role="status" aria-label="Loading franchise details" class="space-y-5 p-4 sm:p-7">
            <div class="h-20 animate-pulse rounded-2xl bg-slate-200/70"></div>
            <div class="grid gap-5 md:grid-cols-2">
                <div class="h-56 animate-pulse rounded-2xl bg-slate-200/70"></div>
                <div class="h-56 animate-pulse rounded-2xl bg-slate-200/70"></div>
            </div>
            <div class="h-32 animate-pulse rounded-2xl bg-slate-200/70"></div>
        </div>
        <Teleport to="body">
            <EditFranchiseSection ref="sectionEditor" @saved="sectionSaved" />
        </Teleport>
    </dialog>
</template>
