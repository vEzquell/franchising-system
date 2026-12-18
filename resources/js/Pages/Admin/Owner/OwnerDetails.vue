<script setup>
import { inject, onBeforeUnmount, ref, useId } from 'vue'
import { Car, FileText, MapPin, Phone, Users, X } from 'lucide-vue-next'
import { formatOwnerName } from '@/lib/formatOwnerName'
import http from '@/lib/http'

const route = inject('route')
const dialog = ref(null)
const titleId = useId()
const owner = ref(null)
const details = ref(null)
const loading = ref(false)
const loadError = ref('')
let request

const dateFormatter = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeZone: 'UTC' })
const formatDate = value => value ? dateFormatter.format(new Date(`${value}T00:00:00Z`)) : 'Not recorded'
const statusClasses = {
    active: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    expired: 'bg-rose-50 text-rose-800 ring-rose-200',
    suspended: 'bg-amber-50 text-amber-800 ring-amber-200',
    unavailable: 'bg-slate-100 text-slate-700 ring-slate-200',
}
const vehicleFields = [
    ['plate_number', 'Plate number'],
    ['mv_file_no', 'MV file number'],
    ['motor_number', 'Motor number'],
    ['chassis_number', 'Chassis number'],
]

async function loadDetails() {
    request?.abort()
    const current = new AbortController()
    request = current
    loading.value = true
    loadError.value = ''

    try {
        const { data } = await http.get(route('owners.details', owner.value.id), { signal: current.signal })
        if (!current.signal.aborted) details.value = data
    } catch (error) {
        if (current.signal.aborted) return
        loadError.value = error.response?.status === 404 ? 'This owner record is no longer available.' : 'Unable to load this owner’s franchises.'
    } finally {
        if (request === current) loading.value = false
    }
}

function show(record) {
    owner.value = record
    details.value = null
    if (!dialog.value.open) dialog.value.showModal()
    loadDetails()
}

function stopLoading() {
    if (!dialog.value.open) request?.abort()
}

onBeforeUnmount(() => request?.abort())
defineExpose({ show })
</script>

<template>
    <dialog ref="dialog" :aria-labelledby="titleId" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-4xl overflow-y-auto p-0" @close="stopLoading">
        <header class="admin-panel-header sticky top-0 z-10 flex items-center justify-between gap-3 bg-white">
            <div class="flex min-w-0 items-center gap-3">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-brand-100 text-brand-900">
                    <Users aria-hidden="true" class="size-5" />
                </span>
                <div class="min-w-0">
                    <p class="text-xs font-medium text-slate-600">Owner details</p>
                    <h2 :id="titleId" class="mt-0.5 text-xl font-bold wrap-anywhere text-brand-900">{{ formatOwnerName(owner) }}</h2>
                </div>
            </div>
            <button type="button" autofocus aria-label="Close owner details" class="shrink-0 rounded-xl p-2 text-slate-600 hover:bg-brand-50 focus-visible:outline-2 focus-visible:outline-brand-600" @click="dialog.close()">
                <X aria-hidden="true" class="size-5" />
            </button>
        </header>

        <div v-if="owner" class="space-y-6 p-4 sm:p-6">
            <dl class="grid gap-4 rounded-xl border border-brand-100 bg-brand-50/60 p-4 sm:grid-cols-[1fr_2fr]">
                <div class="flex min-w-0 gap-2.5">
                    <Phone aria-hidden="true" class="mt-0.5 size-4 shrink-0 text-brand-700" />
                    <div class="min-w-0">
                        <dt class="text-xs font-medium text-slate-600">Contact number</dt>
                        <dd class="mt-1 text-sm font-medium wrap-anywhere text-slate-900">{{ owner.contact_number || 'Not recorded' }}</dd>
                    </div>
                </div>
                <div class="flex min-w-0 gap-2.5">
                    <MapPin aria-hidden="true" class="mt-0.5 size-4 shrink-0 text-brand-700" />
                    <div class="min-w-0">
                        <dt class="text-xs font-medium text-slate-600">Address</dt>
                        <dd class="mt-1 text-sm font-medium wrap-anywhere text-slate-900">{{ owner.address || 'Not recorded' }}</dd>
                    </div>
                </div>
            </dl>

            <section :aria-labelledby="`${titleId}-franchises`" class="space-y-3">
                <div class="flex items-center gap-2.5">
                    <h3 :id="`${titleId}-franchises`" class="text-base font-semibold text-brand-900">Current franchises</h3>
                    <span v-if="details" class="rounded-full bg-brand-100 px-2.5 py-0.5 text-xs font-bold tabular-nums text-brand-900">{{ details.franchises.length }}</span>
                </div>

                <p v-if="loading" role="status" class="rounded-xl border border-brand-100 p-4 text-sm text-slate-600">Loading franchises…</p>
                <div v-else-if="loadError" role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    <p>{{ loadError }}</p>
                    <button type="button" class="font-semibold underline" @click="loadDetails">Retry</button>
                </div>
                <p v-else-if="!details?.franchises.length" class="rounded-xl border border-dashed border-brand-200 p-5 text-sm text-slate-600">This owner has no current franchises.</p>

                <template v-else>
                    <p v-if="!details.can_view_franchise_details" class="text-sm text-slate-600">Vehicle, TTFO, and liner details require franchise access.</p>
                    <article v-for="franchise in details.franchises" :key="franchise.id" class="overflow-hidden rounded-xl border border-brand-200">
                        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-brand-100 bg-brand-50/60 px-4 py-3.5 sm:px-5">
                            <h4 class="flex min-w-0 items-center gap-2.5 text-base font-bold wrap-anywhere text-brand-900">
                                <FileText aria-hidden="true" class="size-4 shrink-0" />
                                {{ franchise.franchise_number }}
                            </h4>
                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold capitalize ring-1 ring-inset" :class="statusClasses[franchise.status] ?? statusClasses.unavailable">
                                {{ franchise.status || 'Unknown' }}
                            </span>
                        </header>

                        <div class="grid" :class="{ 'sm:grid-cols-2': details.can_view_franchise_details }">
                            <div class="p-4 sm:p-5">
                                <h5 class="text-sm font-semibold text-slate-900">Franchise details</h5>
                                <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-4 text-sm">
                                    <div><dt class="text-xs text-slate-600">Owned since</dt><dd class="mt-1">{{ formatDate(franchise.started_at) }}</dd></div>
                                    <div><dt class="text-xs text-slate-600">Date issued</dt><dd class="mt-1">{{ formatDate(franchise.date_issued) }}</dd></div>
                                    <div><dt class="text-xs text-slate-600">Expiration date</dt><dd class="mt-1">{{ formatDate(franchise.expiration_date) }}</dd></div>
                                    <template v-if="details.can_view_franchise_details">
                                        <div><dt class="text-xs text-slate-600">TTFO No.</dt><dd class="mt-1 wrap-anywhere">{{ franchise.ttfo_number || 'Not recorded' }}</dd></div>
                                        <div class="col-span-2 min-w-0"><dt class="text-xs text-slate-600">Liner</dt><dd class="mt-1 wrap-anywhere">{{ franchise.liner?.name || 'Not assigned' }}<span v-if="franchise.liner?.route" class="mt-0.5 block text-xs text-slate-600">{{ franchise.liner.route }}</span></dd></div>
                                    </template>
                                </dl>
                            </div>

                            <div v-if="details.can_view_franchise_details" class="min-w-0 border-t border-brand-100 bg-slate-50/70 p-4 sm:border-t-0 sm:border-l sm:p-5">
                                <h5 class="flex items-center gap-2 text-sm font-semibold text-slate-900">
                                    <Car aria-hidden="true" class="size-4 text-brand-700" /> Assigned vehicles
                                </h5>
                                <p v-if="!franchise.vehicles.length" class="mt-3 text-sm text-slate-600">No current vehicle assigned.</p>
                                <ul v-else class="mt-3 space-y-3">
                                    <li v-for="vehicle in franchise.vehicles" :key="vehicle.id" class="rounded-lg border border-brand-100 bg-white p-3">
                                        <p class="text-sm font-semibold wrap-anywhere text-brand-900">{{ vehicle.make_type || 'Vehicle' }}</p>
                                        <dl class="mt-2.5 grid grid-cols-2 gap-3 text-sm">
                                            <div v-for="[field, label] in vehicleFields" :key="field" class="min-w-0">
                                                <dt class="text-xs text-slate-600">{{ label }}</dt>
                                                <dd class="mt-1 wrap-anywhere">{{ vehicle[field] || 'Not recorded' }}</dd>
                                            </div>
                                        </dl>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </article>
                </template>
            </section>
        </div>
    </dialog>
</template>
