<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { ChevronLeft, ChevronRight, RefreshCw, Search, Tags, X } from 'lucide-vue-next'
import { inject, reactive, ref, watch } from 'vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'

const props = defineProps({
    franchises: { type: Object, required: true },
    filters: { type: Object, required: true },
    currentYear: { type: Number, required: true },
    canProcessStickers: { type: Boolean, required: true },
})

const route = inject('route')
const page = usePage()
const filters = reactive({ ...props.filters })
const dialog = ref(null)
const selectedFranchise = ref(null)
const form = useForm({ year: props.filters.year, sticker_id: null, replacement_reason: '' })

const statuses = {
    pending_release: { label: 'Pending release', style: 'bg-amber-50 text-amber-800' },
    released: { label: 'Released', style: 'bg-green-50 text-green-800' },
    needs_replacement: { label: 'Needs re-release', style: 'bg-orange-50 text-orange-800' },
}

watch(() => props.filters, value => Object.assign(filters, value))

function applyFilters() {
    router.get(route('stickers.index'), filters)
}

function requestReplacement(franchise) {
    selectedFranchise.value = franchise
    form.clearErrors()
    form.year = props.filters.year
    form.sticker_id = franchise.sticker_id
    form.replacement_reason = ''
    dialog.value.showModal()
}

function submitReplacement() {
    form.post(route('stickers.replace', { franchise: selectedFranchise.value.id }), {
        preserveScroll: true,
        onSuccess: () => dialog.value?.close(),
    })
}

</script>

<template>
    <AuthenticatedLayout>
        <Head title="Sticker Management" />

        <div class="min-h-full bg-[#E3F2FD]/30 p-4 md:p-6">
            <p v-if="page.flash.success" role="status" class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-800">
                {{ page.flash.success }}
            </p>

            <section class="overflow-hidden rounded-xl border border-[#90CAF9]/50 bg-white shadow-sm">
                <header class="flex flex-col gap-4 border-b border-[#E3F2FD] p-5 xl:flex-row xl:items-center xl:justify-between">
                    <div>
                        <div class="flex items-center gap-2">
                            <Tags aria-hidden="true" class="h-6 w-6 text-[#0D47A1]" />
                            <h1 class="text-xl font-bold text-[#0D47A1]">Sticker Management</h1>
                        </div>
                        <p class="mt-1 text-sm text-gray-500">Approving a Sticker transaction records its release.</p>
                    </div>

                    <form class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center" @submit.prevent="applyFilters">
                        <div class="relative">
                            <Search aria-hidden="true" class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[#2196F3]" />
                            <input v-model="filters.search" type="search" aria-label="Search by franchise number" maxlength="50"
                                placeholder="Search franchise number..."
                                class="w-full rounded-lg border border-[#90CAF9] py-2.5 pl-10 pr-4 text-sm text-gray-700 outline-none focus:ring-2 focus:ring-[#90CAF9]/50 sm:w-56" />
                        </div>
                        <select v-model="filters.status" aria-label="Filter by release status"
                            class="rounded-lg border border-[#90CAF9] bg-white px-3 py-2.5 text-sm">
                            <option value="">All statuses</option>
                            <option value="pending_release">Pending release</option>
                            <option value="released">Released</option>
                            <option value="needs_replacement">Needs re-release</option>
                        </select>
                        <label class="flex items-center gap-2 rounded-lg border border-[#90CAF9] px-3 py-2.5 text-sm text-gray-700 focus-within:ring-2 focus-within:ring-[#90CAF9]/50">
                            Year
                            <input v-model="filters.year" type="number" min="1900" :max="currentYear" required class="min-w-0 flex-1 outline-none sm:w-18" />
                        </label>
                        <button type="submit" class="shrink-0 rounded-lg bg-[#2196F3] px-4 py-2.5 text-sm font-semibold text-white hover:bg-[#0D47A1]">
                            Apply filters
                        </button>
                    </form>
                </header>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[650px] text-left text-sm">
                        <thead class="bg-[#E3F2FD] text-[#0D47A1]">
                            <tr>
                                <th scope="col" class="px-5 py-4 font-semibold">Franchise number</th>
                                <th scope="col" class="px-5 py-4 font-semibold">Sticker number</th>
                                <th scope="col" class="px-5 py-4 font-semibold">Release status</th>
                                <th v-if="canProcessStickers" scope="col" class="px-5 py-4 text-center font-semibold">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#E3F2FD]">
                            <tr v-for="franchise in franchises.data" :key="franchise.id" class="align-top hover:bg-blue-50/50">
                                <th scope="row" class="px-5 py-4 font-semibold text-gray-800">{{ franchise.franchise_number }}</th>
                                <td class="px-5 py-4 text-gray-700">{{ franchise.sticker_number || '—' }}</td>
                                <td class="px-5 py-4">
                                    <span class="inline-block rounded-full px-3 py-1 text-xs font-semibold"
                                        :class="statuses[franchise.sticker_status].style">
                                        {{ statuses[franchise.sticker_status].label }}
                                    </span>
                                </td>
                                <td v-if="canProcessStickers" class="px-5 py-4 text-center">
                                    <button v-if="['released', 'voided'].includes(franchise.record_status)" type="button"
                                        class="inline-flex rounded-lg bg-[#E3F2FD] p-2 text-[#0D47A1] hover:bg-[#90CAF9]"
                                        title="Request replacement"
                                        :aria-label="`Request replacement for ${franchise.franchise_number}`" @click="requestReplacement(franchise)">
                                        <RefreshCw aria-hidden="true" class="h-4 w-4" />
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="!franchises.data.length">
                                <td :colspan="canProcessStickers ? 4 : 3" class="px-5 py-16 text-center">
                                    <Tags aria-hidden="true" class="mx-auto mb-3 h-10 w-10 text-[#2196F3]" />
                                    <p class="font-medium text-gray-700">No franchises found</p>
                                    <p class="mt-1 text-gray-500">Try another search or filter.</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <footer class="flex flex-col gap-3 border-t border-[#E3F2FD] px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm text-gray-500">Showing {{ franchises.from ?? 0 }} to {{ franchises.to ?? 0 }} of {{ franchises.total }} franchises</p>
                    <nav class="flex items-center gap-3 text-sm text-[#0D47A1]" aria-label="Sticker pagination">
                        <Link v-if="franchises.prev_page_url" :href="franchises.prev_page_url" class="rounded-lg border border-[#90CAF9] p-2 hover:bg-[#E3F2FD]" aria-label="Previous page">
                            <ChevronLeft aria-hidden="true" class="h-4 w-4" />
                        </Link>
                        <button v-else type="button" disabled class="rounded-lg border border-[#90CAF9] p-2 opacity-40" aria-label="Previous page">
                            <ChevronLeft aria-hidden="true" class="h-4 w-4" />
                        </button>
                        <span v-if="franchises.current_page <= franchises.last_page">Page {{ franchises.current_page }} of {{ franchises.last_page }}</span>
                        <Link v-if="franchises.next_page_url" :href="franchises.next_page_url" class="rounded-lg border border-[#90CAF9] p-2 hover:bg-[#E3F2FD]" aria-label="Next page">
                            <ChevronRight aria-hidden="true" class="h-4 w-4" />
                        </Link>
                        <button v-else type="button" disabled class="rounded-lg border border-[#90CAF9] p-2 opacity-40" aria-label="Next page">
                            <ChevronRight aria-hidden="true" class="h-4 w-4" />
                        </button>
                    </nav>
                </footer>
            </section>
        </div>

        <dialog ref="dialog" aria-labelledby="sticker-action-title"
            class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-xl border border-[#90CAF9]/50 bg-white p-0 shadow-2xl backdrop:bg-black/50"
            @cancel="form.processing && $event.preventDefault()">
            <form v-if="selectedFranchise" class="space-y-4 p-5" @submit.prevent="submitReplacement">
                <div class="flex items-start justify-between gap-4 border-b border-[#E3F2FD] pb-4">
                    <div>
                        <h2 id="sticker-action-title" class="text-lg font-bold text-[#0D47A1]">Request replacement</h2>
                        <p class="mt-1 text-sm text-gray-500">{{ selectedFranchise.franchise_number }} · {{ form.year }}</p>
                    </div>
                    <button type="button" aria-label="Close replacement dialog" :disabled="form.processing"
                        class="rounded-lg p-2 text-gray-500 hover:bg-blue-50 disabled:opacity-50" @click="dialog.close()">
                        <X aria-hidden="true" class="h-5 w-5" />
                    </button>
                </div>
                <p v-if="selectedFranchise.record_status === 'released'" class="text-sm text-gray-700">
                    Requesting a replacement voids the current sticker immediately.
                </p>
                <label class="flex flex-col gap-1 text-sm font-medium text-gray-700">
                    Reason for replacement
                    <textarea v-model="form.replacement_reason" required maxlength="1000" rows="3"
                        class="rounded-lg border border-[#90CAF9] px-3 py-2.5 focus:outline-[#2196F3]" />
                </label>
                <ul v-if="form.hasErrors" role="alert" class="space-y-1 text-sm text-red-700">
                    <li v-for="(message, field) in form.errors" :key="field">{{ message }}</li>
                </ul>
                <div class="flex justify-end gap-3 border-t border-[#E3F2FD] pt-5">
                    <button type="button" :disabled="form.processing" class="rounded-lg border border-gray-200 px-4 py-2.5 text-sm text-gray-600 disabled:opacity-50"
                        @click="dialog.close()">Cancel</button>
                    <button type="submit" :disabled="form.processing"
                        class="rounded-lg bg-[#2196F3] px-4 py-2.5 text-sm font-semibold text-white hover:bg-[#0D47A1] disabled:opacity-50">
                        {{ form.processing ? 'Saving…' : 'Request replacement' }}
                    </button>
                </div>
            </form>
        </dialog>
    </AuthenticatedLayout>
</template>
