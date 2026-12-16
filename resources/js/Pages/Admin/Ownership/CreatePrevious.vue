<script setup>
import { inject, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { FileText, X } from 'lucide-vue-next'
import Attachments from '../Transactions/Attachments.vue'
import FranchiseSelect from '../Transactions/FranchiseSelect.vue'
import { formatOwnerName } from '@/lib/formatOwnerName'
import http from '@/lib/http'

defineProps({ today: { type: String, required: true }, canCreateOwner: Boolean })
const emit = defineEmits(['saved', 'close'])
const route = inject('route')
const dialog = ref(null)
const ownerSearchInput = ref(null)
const franchise = ref(null)
const ownerMode = ref('existing')
const ownerSearch = ref('')
const selectedOwner = ref(null)
const ownerOptions = ref([])
const ownersExpanded = ref(false)
const activeOwner = ref(-1)
const owner = reactive({ first_name: '', middle_name: '', last_name: '', suffix: '' })
const ownerFields = [
    { key: 'first_name', label: 'First name', required: true },
    { key: 'last_name', label: 'Last name', required: true },
    { key: 'middle_name', label: 'Middle name' },
    { key: 'suffix', label: 'Suffix' },
]
const nameMatches = ref([])
const nameMatchError = ref(false)
const confirmDistinctOwner = ref(false)
const startedAt = ref('')
const endedAt = ref('')
const files = ref([])
const errors = ref({})
const errorMessage = ref('')
const loadingOwners = ref(false)
const ownerSearchError = ref('')
const saving = ref(false)
let searchRequest
let searchTimer

watch([ownerMode, owner], () => {
    confirmDistinctOwner.value = false
    delete errors.value.confirm_distinct_owner
})

watch(() => ownerMode.value === 'new' ? [owner.first_name.trim(), owner.last_name.trim()].filter(Boolean).join(' ') : '', (search, _, onCleanup) => {
    nameMatches.value = []
    nameMatchError.value = false
    if ([...search].length < 2) return

    const request = new AbortController()
    const debounce = setTimeout(async () => {
        try {
            const { data } = await http.get(route('ownerships.owners'), {
                params: { search: [...search].slice(0, 100).join('') },
                signal: request.signal,
            })
            if (!request.signal.aborted) nameMatches.value = data.owners
        } catch {
            if (!request.signal.aborted) nameMatchError.value = true
        }
    }, 250)

    onCleanup(() => {
        clearTimeout(debounce)
        request.abort()
    })
})

async function loadOwners() {
    clearTimeout(searchTimer)
    searchRequest?.abort()
    const current = new AbortController()
    searchRequest = current
    loadingOwners.value = true
    ownerSearchError.value = ''
    try {
        const { data } = await http.get(route('ownerships.owners'), {
            params: { search: ownerSearch.value },
            signal: current.signal,
        })
        if (!current.signal.aborted) {
            ownerOptions.value = data.owners
            activeOwner.value = -1
        }
    } catch {
        if (!current.signal.aborted) ownerSearchError.value = 'Unable to load owners.'
    } finally {
        if (searchRequest === current && !current.signal.aborted) loadingOwners.value = false
    }
}

function searchOwners(event) {
    ownerSearch.value = event.target.value
    clearTimeout(searchTimer)
    searchRequest?.abort()
    selectedOwner.value = null
    delete errors.value.franchise_owner_id
    ownerOptions.value = []
    activeOwner.value = -1
    ownerSearchError.value = ''
    ownersExpanded.value = true
    loadingOwners.value = true
    searchTimer = setTimeout(loadOwners, 250)
}

function openOwnerSearch() {
    if (ownersExpanded.value) return
    ownersExpanded.value = true
    ownerOptions.value = []
    activeOwner.value = -1
    loadOwners()
}

function chooseOwner(option) {
    ownerMode.value = 'existing'
    selectedOwner.value = option
    ownerSearch.value = formatOwnerName(option)
    delete errors.value.franchise_owner_id
    ownersExpanded.value = false
}

async function chooseNameMatch(option) {
    chooseOwner(option)
    await nextTick()
    ownerSearchInput.value?.focus()
}

function ownerKeydown(event) {
    if (event.key === 'Escape' && ownersExpanded.value) {
        event.preventDefault()
        event.stopPropagation()
        ownersExpanded.value = false
    } else if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault()
        openOwnerSearch()
        const lastIndex = ownerOptions.value.length - 1
        if (lastIndex < 0) return
        activeOwner.value = event.key === 'ArrowDown'
            ? Math.min(lastIndex, activeOwner.value + 1)
            : activeOwner.value < 0 ? lastIndex : Math.max(0, activeOwner.value - 1)
    } else if (event.key === 'Enter' && ownersExpanded.value) {
        event.preventDefault()
        const option = ownerOptions.value[activeOwner.value] ?? (ownerOptions.value.length === 1 ? ownerOptions.value[0] : null)
        if (option) chooseOwner(option)
    }
}

watch(activeOwner, index => {
    if (index >= 0) document.getElementById(`previous-owner-option-${index}`)?.scrollIntoView({ block: 'nearest' })
}, { flush: 'post' })

onMounted(() => {
    dialog.value.showModal()
})
onBeforeUnmount(() => {
    clearTimeout(searchTimer)
    searchRequest?.abort()
})

async function submit() {
    if (saving.value) return
    errors.value = {}
    errorMessage.value = ''
    if (!franchise.value) errors.value.franchise_id = 'Select a franchise.'
    if (ownerMode.value === 'existing' && !selectedOwner.value) errors.value.franchise_owner_id = 'Select a previous owner from the results.'
    if (Object.keys(errors.value).length) return

    const payload = new FormData()
    payload.append('franchise_id', franchise.value.id)
    payload.append('started_at', startedAt.value)
    payload.append('ended_at', endedAt.value)
    if (ownerMode.value === 'existing') {
        payload.append('franchise_owner_id', selectedOwner.value.id)
    } else {
        Object.entries(owner).forEach(([field, value]) => payload.append(`owner[${field}]`, value))
        if (confirmDistinctOwner.value) payload.append('confirm_distinct_owner', '1')
    }
    files.value.forEach((attachment, index) => {
        payload.append(`attachments[${index}][document_name]`, attachment.document_name)
        payload.append(`attachments[${index}][document_type]`, 'Franchise certificate')
        payload.append(`attachments[${index}][file]`, attachment.file)
    })

    saving.value = true
    try {
        await http.post(route('ownerships.store'), payload)
        emit('saved', franchise.value.franchise_number)
        dialog.value.close()
    } catch (error) {
        if (error.response?.status === 422) {
            errors.value = Object.fromEntries(Object.entries(error.response.data.errors ?? {}).map(([field, messages]) => [field, messages[0]]))
        } else {
            errorMessage.value = 'Unable to save the previous ownership. Please try again.'
        }
    } finally {
        saving.value = false
    }
}
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" aria-labelledby="add-ownership-title" class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-xl overflow-y-auto rounded-2xl border border-brand-300/50 bg-white p-0 shadow-2xl ring-1 ring-slate-950/5 backdrop:bg-slate-950/60 backdrop:backdrop-blur-xs" @cancel.prevent="!saving && dialog.close()" @close="emit('close')">
            <header class="flex items-center justify-between gap-3 border-b border-brand-100 bg-gradient-to-r from-white to-brand-100/25 px-5 py-4 sm:px-6">
                <div class="flex items-center gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-100 text-brand-900">
                        <FileText aria-hidden="true" class="h-4 w-4" />
                    </span>
                    <h2 id="add-ownership-title" class="text-lg font-bold tracking-tight text-brand-900">Add previous ownership</h2>
                </div>
                <button type="button" aria-label="Close" :disabled="saving" class="rounded-xl p-2 text-slate-500 hover:bg-brand-50 disabled:opacity-50" @click="dialog.close()"><X aria-hidden="true" class="h-5 w-5" /></button>
            </header>
            <form @submit.prevent="submit">
                <p v-if="errorMessage" role="alert" class="mx-5 mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 sm:mx-6">{{ errorMessage }}</p>
                <fieldset :disabled="saving" class="min-w-0 space-y-5 px-5 py-5 sm:px-6">
                    <FranchiseSelect v-model="franchise" search-route="ownerships.franchises" :error="errors.franchise_id" />

                    <div>
                        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                            <label :for="ownerMode === 'existing' ? 'previous-ownership-owner' : 'previous-owner-first-name'" class="text-sm font-medium text-gray-700">Previous owner</label>
                            <button v-if="canCreateOwner" type="button" class="text-sm font-medium text-brand-900 underline" @click="ownerMode = ownerMode === 'existing' ? 'new' : 'existing'">
                                {{ ownerMode === 'existing' ? 'Add a new owner' : 'Choose an existing owner' }}
                            </button>
                        </div>
                        <div v-if="ownerMode === 'existing'" class="relative" @focusout="event => { if (!event.currentTarget.contains(event.relatedTarget)) ownersExpanded = false }">
                            <input
                                id="previous-ownership-owner"
                                ref="ownerSearchInput"
                                :value="ownerSearch"
                                type="search"
                                role="combobox"
                                autocomplete="off"
                                maxlength="100"
                                placeholder="Search by owner name"
                                aria-autocomplete="list"
                                aria-controls="previous-owner-results"
                                :aria-expanded="ownersExpanded"
                                :aria-activedescendant="ownersExpanded && activeOwner >= 0 ? `previous-owner-option-${activeOwner}` : undefined"
                                :aria-invalid="!!errors.franchise_owner_id"
                                :aria-describedby="errors.franchise_owner_id ? 'previous-owner-error' : undefined"
                                class="w-full rounded-xl border border-brand-300/80 bg-slate-50/50 px-3 py-2.5 text-sm focus:border-brand-700 focus:bg-white focus:outline-none focus:ring-3 focus:ring-brand-300/40"
                                @input="searchOwners"
                                @focus="!selectedOwner && openOwnerSearch()"
                                @keydown="ownerKeydown"
                            />
                            <div v-if="ownersExpanded" class="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-xl border border-brand-100 bg-white shadow-lg">
                                <p v-if="loadingOwners" role="status" class="p-3 text-sm text-gray-500">Searching for owners…</p>
                                <p v-else-if="ownerSearchError" role="alert" class="p-3 text-sm text-red-600">{{ ownerSearchError }} <button type="button" class="underline" @click="loadOwners">Retry</button></p>
                                <p v-else-if="!ownerOptions.length" role="status" class="p-3 text-sm text-gray-500">No matching owners.</p>
                                <ul id="previous-owner-results" role="listbox" aria-label="Matching owners">
                                    <li v-for="(option, index) in ownerOptions" :id="`previous-owner-option-${index}`" :key="option.id" role="option" :aria-selected="index === activeOwner" class="cursor-pointer px-3 py-2 text-sm hover:bg-brand-50" :class="{ 'bg-brand-50': index === activeOwner }" @mousedown.prevent @click="chooseOwner(option)">
                                        {{ formatOwnerName(option) }}
                                        <span v-if="option.latest_franchise_number" class="block text-xs text-slate-500">Latest franchise {{ option.latest_franchise_number }}</span>
                                    </li>
                                </ul>
                            </div>
                            <p v-if="errors.franchise_owner_id" id="previous-owner-error" role="alert" class="mt-1 text-sm text-red-600">{{ errors.franchise_owner_id }}</p>
                            <p v-if="selectedOwner" class="mt-2 text-sm text-emerald-700" role="status">
                                Using an existing owner profile<span v-if="selectedOwner.latest_franchise_number"> · Latest franchise {{ selectedOwner.latest_franchise_number }}</span>
                            </p>
                        </div>
                        <div v-if="ownerMode === 'new' || selectedOwner" class="grid gap-3 sm:grid-cols-2" :class="{ 'mt-3': ownerMode === 'existing' }">
                            <div v-for="field in ownerFields" :key="field.key">
                                <label :for="`previous-owner-${field.key.replace('_', '-')}`" class="mb-1 block text-sm">{{ field.label }}</label>
                                <input v-if="ownerMode === 'new'" :id="`previous-owner-${field.key.replace('_', '-')}`" v-model="owner[field.key]" v-uppercase :required="field.required" :maxlength="field.key === 'suffix' ? 20 : 50" class="w-full rounded-xl border border-brand-300/80 bg-slate-50/50 px-3 py-2.5 text-sm" />
                                <input v-else :id="`previous-owner-${field.key.replace('_', '-')}`" :value="selectedOwner[field.key] ?? ''" readonly class="w-full rounded-xl border border-brand-100 bg-brand-50/70 px-3 py-2.5 text-sm text-slate-700" />
                                <p v-if="ownerMode === 'new' && errors[`owner.${field.key}`]" role="alert" class="mt-1 text-sm text-red-600">{{ errors[`owner.${field.key}`] }}</p>
                            </div>
                            <p v-if="ownerMode === 'new' && errors.owner" role="alert" class="text-sm text-red-600 sm:col-span-2">{{ errors.owner }}</p>
                        </div>
                        <div v-if="ownerMode === 'new'" aria-live="polite">
                            <div v-if="nameMatches.length" class="mt-3 rounded-lg border border-brand-100 bg-brand-50 p-3 text-sm">
                                <p class="font-semibold text-brand-900">Possible existing owners</p>
                                <ul class="mt-1 max-h-40 overflow-y-auto">
                                    <li v-for="match in nameMatches" :key="match.id">
                                        <button type="button" class="w-full rounded px-2 py-1.5 text-left hover:bg-white focus-visible:bg-white" @click="chooseNameMatch(match)">
                                            {{ formatOwnerName(match) }}
                                            <span v-if="match.latest_franchise_number" class="block text-xs text-slate-500">Latest franchise {{ match.latest_franchise_number }}</span>
                                        </button>
                                    </li>
                                </ul>
                            </div>
                            <p v-else-if="nameMatchError" class="mt-2 text-sm text-gray-600">Unable to check for existing owners right now.</p>
                            <div v-if="errors.confirm_distinct_owner" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                <p id="distinct-owner-error" role="alert">{{ errors.confirm_distinct_owner }}</p>
                                <label class="mt-2 flex items-start gap-2 font-medium">
                                    <input v-model="confirmDistinctOwner" type="checkbox" aria-describedby="distinct-owner-error" class="mt-0.5 h-4 w-4 shrink-0 accent-brand-900" />
                                    This is a different person with the same name.
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="previous-ownership-started" class="mb-1 block text-sm font-medium text-gray-700">Start date</label>
                            <input id="previous-ownership-started" v-model="startedAt" type="date" required :max="endedAt || today" class="w-full min-w-0 rounded-xl border border-brand-300/80 bg-slate-50/50 px-3 py-2.5 text-sm" />
                            <p v-if="errors.started_at" role="alert" class="mt-1 text-sm text-red-600">{{ errors.started_at }}</p>
                        </div>
                        <div>
                            <label for="previous-ownership-ended" class="mb-1 block text-sm font-medium text-gray-700">End date</label>
                            <input id="previous-ownership-ended" v-model="endedAt" type="date" required :min="startedAt || undefined" :max="today" class="w-full min-w-0 rounded-xl border border-brand-300/80 bg-slate-50/50 px-3 py-2.5 text-sm" />
                            <p v-if="errors.ended_at" role="alert" class="mt-1 text-sm text-red-600">{{ errors.ended_at }}</p>
                        </div>
                    </div>

                    <Attachments v-model="files" default-name="Franchise certificate" :errors="errors" />
                </fieldset>
                <footer class="flex flex-wrap justify-end gap-2 border-t border-brand-100 bg-slate-50/50 px-5 py-4 sm:px-6">
                    <button type="button" :disabled="saving" class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="dialog.close()">Cancel</button>
                    <button type="submit" :disabled="saving" class="rounded-xl bg-brand-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-brand-900 disabled:opacity-50">{{ saving ? 'Saving…' : 'Save previous ownership' }}</button>
                </footer>
            </form>
        </dialog>
    </Teleport>
</template>
