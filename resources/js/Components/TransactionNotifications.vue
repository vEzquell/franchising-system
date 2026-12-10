<script setup>
import { inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Bell } from 'lucide-vue-next'
import http from '@/lib/http'

const route = inject('route')
const panel = ref(null)
const trigger = ref(null)
const open = ref(false)
const unread = ref(0)
const items = ref([])
const page = ref(1)
const hasMore = ref(false)
const loading = ref(false)
const opening = ref(false)
const errorMessage = ref('')
let request
let refreshTimer

async function load(pageNumber = page.value) {
    request?.abort()
    const current = new AbortController()
    request = current
    loading.value = true
    errorMessage.value = ''
    try {
        const { data } = await http.get(route('transactions.notifications.index'), {
            params: { page: pageNumber },
            signal: current.signal,
        })
        if (current.signal.aborted) return
        unread.value = data.unread
        items.value = data.items
        hasMore.value = data.has_more
        page.value = pageNumber
    } catch (error) {
        if (!current.signal.aborted) errorMessage.value = 'Unable to load notifications.'
    } finally {
        if (request === current) loading.value = false
    }
}

function toggle() {
    open.value = !open.value
    if (open.value) load(1)
}

function openTransaction(item) {
    if (opening.value) return
    opening.value = true
    router.post(route('transactions.notifications.open', item.id), {}, {
        preserveState: false,
        onSuccess: () => { open.value = false },
        onFinish: () => { opening.value = false },
    })
}

function closeOutside(event) {
    if (!panel.value?.contains(event.target)) open.value = false
}

function closeOnEscape(event) {
    if (!open.value || event.key !== 'Escape') return
    open.value = false
    trigger.value?.focus()
}

function refresh() {
    if (document.visibilityState === 'visible' && !loading.value && !opening.value) load()
}

onMounted(() => {
    load()
    refreshTimer = setInterval(refresh, 30_000)
    document.addEventListener('visibilitychange', refresh)
    document.addEventListener('click', closeOutside)
})
onBeforeUnmount(() => {
    request?.abort()
    clearInterval(refreshTimer)
    document.removeEventListener('visibilitychange', refresh)
    document.removeEventListener('click', closeOutside)
})
</script>

<template>
    <div ref="panel" class="relative" @keydown.esc="closeOnEscape">
        <button ref="trigger" type="button" :aria-label="'Transaction notifications, ' + unread + ' unread'"
            aria-controls="transaction-notifications" :aria-expanded="open"
            class="relative grid h-10 w-10 place-items-center rounded-xl text-[#0D47A1] hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-[#2196F3]"
            :class="{ 'bg-blue-50': open }" @click="toggle">
            <Bell aria-hidden="true" class="h-5 w-5" />
            <span v-if="unread" aria-hidden="true"
                class="absolute right-0 top-0 min-w-4 rounded-full bg-red-600 px-1 text-center text-[10px] font-bold leading-4 text-white"
            >{{ unread > 99 ? '99+' : unread }}</span>
        </button>
        <section v-if="open" id="transaction-notifications" aria-labelledby="transaction-notifications-title"
            class="fixed inset-x-4 top-[4.5rem] overflow-hidden rounded-2xl border border-blue-100 bg-white shadow-xl shadow-blue-900/10 sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:mt-3 sm:w-80">
            <div class="flex items-center justify-between gap-2 border-b border-blue-100 px-4 py-3">
                <h3 id="transaction-notifications-title" class="text-sm font-bold text-[#0D47A1]">Transaction notifications</h3>
                <span class="text-xs text-slate-600">{{ unread }} unread</span>
            </div>
            <p v-if="errorMessage" role="alert" class="px-4 py-3 text-sm text-red-700">
                {{ errorMessage }} <button type="button" class="underline" @click="load()">Retry</button>
            </p>
            <p v-else-if="!items.length" :role="loading ? 'status' : undefined" class="px-4 py-5 text-sm text-slate-600">
                {{ loading ? 'Loading notifications…' : 'No transaction notifications yet.' }}
            </p>
            <ul v-if="items.length" class="max-h-[min(24rem,55dvh)] divide-y divide-blue-50 overflow-y-auto" :aria-busy="loading">
                <li v-for="item in items" :key="item.id">
                    <button type="button" :disabled="opening" class="flex w-full items-start gap-2.5 px-4 py-3 text-left hover:bg-blue-100/70 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-500"
                        :class="{ 'bg-blue-50/75': !item.read }" @click="openTransaction(item)">
                        <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full" :class="item.read ? 'bg-transparent' : 'bg-blue-600'" aria-hidden="true"></span>
                        <span class="min-w-0">
                            <span v-if="!item.read" class="sr-only">Unread.</span>
                            <span class="block text-sm text-[#0D47A1]" :class="item.read ? 'font-medium' : 'font-bold'">{{ item.title }}</span>
                            <span class="block break-words text-sm text-slate-800">{{ item.transaction_label }}</span>
                            <span class="mt-1 block break-words text-xs text-slate-600">
                                {{ item.actor }} · <time :datetime="item.created_at">{{ new Date(item.created_at).toLocaleString() }}</time>
                            </span>
                        </span>
                    </button>
                </li>
            </ul>
            <div v-if="page > 1 || hasMore" class="flex items-center justify-between gap-2 border-t border-blue-100 px-4 py-2">
                <button type="button" :disabled="page === 1 || loading" class="admin-page-button" @click="load(page - 1)">Newer</button>
                <button type="button" :disabled="!hasMore || loading" class="admin-page-button" @click="load(page + 1)">Older</button>
            </div>
        </section>
    </div>
</template>
