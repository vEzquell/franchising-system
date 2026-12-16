<script setup>
    import { inject, onBeforeUnmount, ref, watch } from 'vue'
    import { Head } from '@inertiajs/vue3'
    import { Users, Search, Plus, Eye, Pencil, Link2, X, ChevronLeft, ChevronRight } from 'lucide-vue-next'
    import AdminPageHeading from '@/Components/AdminPageHeading.vue'
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
    import OwnerForm from './Create.vue'
    import { formatOwnerName as fullName } from '@/lib/formatOwnerName'
    import http from '@/lib/http'

    const props = defineProps({ owners: { type: Object, required: true }, filters: { type: Object, default: () => ({ search: '' }) } })
    const route = inject('route')
    const owners = ref(props.owners)
    const search = ref(props.filters.search ?? '')
    const loading = ref(false)
    const loadError = ref('')
    const notice = ref('')
    const formOpen = ref(false)
    const selected = ref(null)
    const assignOnly = ref(false)
    function openAssign(owner) { openForm(owner, true) }
    const viewed = ref(null)
    const viewDialog = ref(null)
    let searchTimer
    let listRequest

function openForm(owner = null, assignment = false) {
    selected.value = owner
    assignOnly.value = assignment
    formOpen.value = true
}
function openView(owner) {
    viewed.value = owner
    viewDialog.value.showModal()
}
function saved(message) {
    notice.value = message
    loadOwners()
}

async function loadOwners(page = 1) {
    clearTimeout(searchTimer)
    listRequest?.abort()
    const request = new AbortController()
    listRequest = request
    loading.value = true
    loadError.value = ''
    try {
        const { data } = await http.get(route('owners.index'), { params: { search: search.value, page }, signal: request.signal })
        if (request.signal.aborted) return
        if (page > data.owners.last_page) return await loadOwners(data.owners.last_page)
        owners.value = data.owners
    } catch (error) {
        if (!request.signal.aborted) loadError.value = error.response?.status === 403 ? 'You do not have permission to view owners.' : 'Unable to load owners. Refresh the page or try again.'
    } finally {
        if (listRequest === request) loading.value = false
    }
}
watch(search, () => {
    clearTimeout(searchTimer)
    listRequest?.abort()
    searchTimer = setTimeout(() => loadOwners(), 300)
})
watch(() => props.owners, value => { owners.value = value })
watch(() => props.filters.search, value => { search.value = value ?? '' })
onBeforeUnmount(() => { clearTimeout(searchTimer); listRequest?.abort() })
</script>
<template>
    <Head title="Owners" />
    <AuthenticatedLayout>
        <div class="admin-page">
            <p v-if="notice" role="status" class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-800">{{ notice }}</p>
            <p v-if="loadError" role="alert" class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ loadError }} <button type="button" class="underline" @click="loadOwners()">Retry</button></p>
            <p v-if="loading" role="status" class="mb-3 text-sm text-gray-500">Loading owners...</p>
            <div class="admin-panel">
                <div class="admin-panel-header flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <AdminPageHeading title="Owners" :icon="Users" :count="owners.total">
                        Manage owner names, contact numbers, and addresses.
                    </AdminPageHeading>
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                        <div class="relative"><Search aria-hidden="true" class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-brand-700" /><input v-model="search" type="search" aria-label="Search owners" maxlength="255" placeholder="Name, address or contact..." class="admin-search sm:w-72" /></div>
                        <button type="button" class="admin-primary-button" @click="openForm()"><Plus class="h-4 w-4" /> Add Owner</button>
                    </div>
                </div>
                <div class="overflow-x-auto" :aria-busy="loading">
                    <table class="w-full min-w-[850px] text-left text-sm">
                        <thead class="admin-table-head"><tr><th scope="col" class="px-5 py-4">#</th><th scope="col" class="px-5 py-4">Owner</th><th scope="col" class="px-5 py-4">Contact number</th><th scope="col" class="px-5 py-4">Address</th><th scope="col" class="px-5 py-4 text-center">Actions</th></tr></thead>
                        <tbody class="admin-table-body">
                            <tr v-for="(owner, index) in owners.data" :key="owner.id" class="hover:bg-brand-50/50">
                                <td class="px-5 py-4 text-gray-500">{{ owners.from + index }}</td><td class="px-5 py-4 font-semibold text-gray-800">{{ fullName(owner) }}</td><td class="px-5 py-4 text-gray-600">{{ owner.contact_number || 'Not set' }}</td><td class="max-w-xs px-5 py-4 text-gray-600 break-words">{{ owner.address || 'Not set' }}</td>
                                <td class="px-5 py-4"><div class="flex justify-center gap-2"><button type="button" title="View owner" :aria-label="`View ${fullName(owner)}`" class="rounded-lg bg-slate-100 p-2 text-slate-700 hover:bg-slate-200" @click="openView(owner)"><Eye aria-hidden="true" class="h-4 w-4" /></button><button type="button" title="Edit owner" :aria-label="`Edit ${fullName(owner)}`" class="rounded-lg bg-brand-100 p-2 text-brand-900 hover:bg-brand-300" @click="openForm(owner)"><Pencil aria-hidden="true" class="h-4 w-4" /></button><button type="button" title="Assign franchise" :aria-label="`Assign franchise to ${fullName(owner)}`" class="rounded-lg bg-violet-50 p-2 text-violet-700 hover:bg-violet-100" @click="openAssign(owner)"><Link2 aria-hidden="true" class="h-4 w-4" /></button></div></td>
                            </tr>
                            <tr v-if="!owners.data.length"><td colspan="5" class="px-5 py-16 text-center"><Users class="mx-auto mb-3 h-10 w-10 text-brand-700" /><p class="font-medium text-gray-700">No owners found</p><p class="mt-1 text-gray-500">{{ search ? 'Try another search.' : 'Add an owner to get started.' }}</p></td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="admin-pagination">
                    <p class="text-sm text-gray-500">Showing {{ owners.from ?? 0 }} to {{ owners.to ?? 0 }} of {{ owners.total }} owners</p>
                    <nav aria-label="Owner pagination"><button type="button" :disabled="loading || !owners.prev_page_url" aria-label="Previous page" class="admin-page-button" @click="loadOwners(owners.current_page - 1)"><ChevronLeft class="h-4 w-4" /></button><span class="admin-page-number">Page {{ owners.current_page }} of {{ owners.last_page }}</span><button type="button" :disabled="loading || !owners.next_page_url" aria-label="Next page" class="admin-page-button" @click="loadOwners(owners.current_page + 1)"><ChevronRight class="h-4 w-4" /></button></nav>
                </div>
            </div>
        </div>
        <OwnerForm v-model:open="formOpen" :owner="selected" :assign-only="assignOnly" with-franchise @saved="saved" />
        <dialog ref="viewDialog" aria-labelledby="owner-view-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-md overflow-y-auto p-0">
            <header class="admin-panel-header flex items-center justify-between gap-3">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-brand-100 text-brand-900"><Users aria-hidden="true" class="h-4 w-4" /></span>
                    <h2 id="owner-view-title" class="text-lg font-bold tracking-tight text-brand-900">Owner details</h2>
                </div>
                <button type="button" aria-label="Close owner details" class="rounded-xl p-2 text-slate-500 hover:bg-brand-50" @click="viewDialog.close()"><X aria-hidden="true" class="h-5 w-5" /></button>
            </header>
            <div v-if="viewed" class="p-5 sm:p-6">
                <dl class="space-y-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 text-sm text-slate-800">
                    <div><dt class="text-xs font-medium text-slate-500">Name</dt><dd class="mt-1 break-words font-semibold">{{ fullName(viewed) }}</dd></div>
                    <div><dt class="text-xs font-medium text-slate-500">Contact number</dt><dd class="mt-1 break-words">{{ viewed.contact_number || 'Not set' }}</dd></div>
                    <div><dt class="text-xs font-medium text-slate-500">Address</dt><dd class="mt-1 break-words">{{ viewed.address || 'Not set' }}</dd></div>
                </dl>
            </div>
        </dialog>
    </AuthenticatedLayout>
</template>
