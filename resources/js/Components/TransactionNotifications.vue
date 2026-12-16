<script setup>
import { inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { ArrowUpRight, Bell, CheckCheck, ChevronLeft, ChevronRight, Inbox } from 'lucide-vue-next'
import http from '@/lib/http'

const route = inject('route')
const inertiaPage = usePage()
const panel = ref(null)
const trigger = ref(null)
const open = ref(false)
const unread = ref(0)
const items = ref([])
const page = ref(1)
const hasMore = ref(false)
const loading = ref(false)
const opening = ref(false)
const markingAll = ref(false)
const errorMessage = ref('')
const markAllError = ref('')
let request
let refreshTimer
let notificationSound
let hasLoaded = false

function playNotificationSound() {
    document.removeEventListener('click', playNotificationSound)
    const sound = notificationSound
    if (!sound) return

    sound.currentTime = 0
    sound.play().catch(error => {
        // Retry after a click if the browser blocks playback before the user interacts.
        if (error.name === 'NotAllowedError' && notificationSound === sound) {
            document.addEventListener('click', playNotificationSound, { once: true })
        }
    })
}

async function load(pageNumber = page.value) {
    if (markingAll.value) return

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
        // Use the first load as a baseline so existing unread notifications stay silent.
        if (hasLoaded && data.unread > unread.value) playNotificationSound()
        hasLoaded = true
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
    if (open.value) {
        markAllError.value = ''
        load(1)
    }
}

async function markAllAsRead() {
    if (!unread.value || loading.value || opening.value || markingAll.value) return

    markingAll.value = true
    markAllError.value = ''
    try {
        await http.post(route('transactions.notifications.read-all'))
        unread.value = 0
        items.value = items.value.map(item => ({ ...item, read: true }))
    } catch {
        markAllError.value = 'Unable to mark notifications as read. Try again.'
    } finally {
        markingAll.value = false
    }
}

function openTransaction(item) {
    if (opening.value || markingAll.value) return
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

function formatTime(dateString) {
    const date = new Date(dateString)
    const diffSeconds = Math.floor((Date.now() - date.getTime()) / 1000)

    if (diffSeconds < 60) return 'Just now'
    if (diffSeconds < 3600) return `${Math.floor(diffSeconds / 60)}m ago`
    if (diffSeconds < 86400) return `${Math.floor(diffSeconds / 3600)}h ago`
    if (diffSeconds < 604800) return `${Math.floor(diffSeconds / 86400)}d ago`

    return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

onMounted(() => {
    notificationSound = new Audio(`${inertiaPage.props.ziggy.url}/sounds/iPhone_sound_effect.mp3`)
    notificationSound.preload = 'auto'
    load()
    refreshTimer = setInterval(refresh, 30_000)
    document.addEventListener('visibilitychange', refresh)
    document.addEventListener('click', closeOutside)
})
onBeforeUnmount(() => {
    request?.abort()
    clearInterval(refreshTimer)
    notificationSound?.pause()
    notificationSound = null
    document.removeEventListener('click', playNotificationSound)
    document.removeEventListener('visibilitychange', refresh)
    document.removeEventListener('click', closeOutside)
})
</script>

<template>
    <div ref="panel" class="relative" @keydown.esc="closeOnEscape">
        <!-- Trigger Button -->
        <button
            ref="trigger"
            type="button"
            :aria-label="'Transaction notifications, ' + unread + ' unread'"
            aria-controls="transaction-notifications"
            :aria-expanded="open"
            class="group relative grid h-10 w-10 place-items-center rounded-xl text-brand-900 transition-colors hover:bg-brand-50/90 focus-visible:outline-2 focus-visible:outline-brand-700"
            :class="{ 'bg-brand-50 ring-1 ring-brand-200/70': open }"
            @click="toggle"
        >
            <Bell aria-hidden="true" class="h-5 w-5 transition-transform duration-150 group-hover:scale-105" />
            <span
                v-if="unread"
                aria-hidden="true"
                class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold leading-none text-white ring-2 ring-white"
            >
                {{ unread > 99 ? '99+' : unread }}
            </span>
        </button>

        <!-- Dropdown Panel -->
        <Transition
            enter-active-class="transition duration-150 ease-out"
            enter-from-class="translate-y-1 opacity-0 scale-[0.98]"
            enter-to-class="translate-y-0 opacity-100 scale-100"
            leave-active-class="transition duration-100 ease-in"
            leave-from-class="translate-y-0 opacity-100 scale-100"
            leave-to-class="translate-y-1 opacity-0 scale-[0.98]"
        >
            <section
                v-if="open"
                id="transaction-notifications"
                aria-labelledby="transaction-notifications-title"
                class="fixed inset-x-4 top-[4.5rem] z-50 overflow-hidden rounded-2xl border border-slate-200/90 bg-white shadow-2xl shadow-slate-900/12 sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:mt-2.5 sm:w-96"
            >
                <!-- Header -->
                <div class="border-b border-slate-100 bg-slate-50/60 px-4 py-3.5">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <h3 id="transaction-notifications-title" class="text-sm font-bold tracking-tight text-slate-900">
                                Notifications
                            </h3>
                            <span
                                role="status"
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold"
                                :class="unread ? 'bg-brand-100 text-brand-900' : 'bg-slate-200/70 text-slate-600'"
                            >
                                {{ unread }} new
                            </span>
                        </div>

                        <button
                            type="button"
                            :disabled="!unread || loading || opening || markingAll"
                            class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold text-brand-900 transition-colors hover:bg-brand-100/70 disabled:cursor-default disabled:text-slate-400 disabled:hover:bg-transparent"
                            @click="markAllAsRead"
                        >
                            <CheckCheck aria-hidden="true" class="h-3.5 w-3.5" />
                            <span>{{ markingAll ? 'Marking…' : 'Mark all read' }}</span>
                        </button>
                    </div>

                    <p v-if="markAllError" role="alert" class="mt-2 rounded-lg bg-red-50 px-2.5 py-1.5 text-xs font-medium text-red-700">
                        {{ markAllError }}
                    </p>
                </div>

                <!-- Error State -->
                <div v-if="errorMessage" role="alert" class="flex flex-col items-center justify-center px-6 py-10 text-center">
                    <p class="text-sm font-medium text-red-700">{{ errorMessage }}</p>
                    <button
                        type="button"
                        class="mt-3 rounded-lg bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 transition-colors hover:bg-red-100"
                        @click="load()"
                    >
                        Try again
                    </button>
                </div>

                <!-- Loading Skeleton State -->
                <div v-else-if="loading && !items.length" role="status" class="divide-y divide-slate-100">
                    <span class="sr-only">Loading notifications…</span>
                    <div v-for="n in 3" :key="n" class="flex items-start gap-3 px-4 py-3.5 animate-pulse">
                        <div class="h-9 w-9 shrink-0 rounded-full bg-slate-200/80"></div>
                        <div class="flex-1 space-y-2 py-0.5">
                            <div class="h-3.5 w-3/4 rounded bg-slate-200/80"></div>
                            <div class="h-3 w-1/2 rounded bg-slate-100"></div>
                            <div class="h-2.5 w-1/3 rounded bg-slate-100"></div>
                        </div>
                    </div>
                </div>

                <!-- Empty State -->
                <div v-else-if="!items.length" class="flex flex-col items-center justify-center px-6 py-12 text-center">
                    <div class="mb-3 grid h-11 w-11 place-items-center rounded-full bg-brand-50 text-brand-900">
                        <Inbox aria-hidden="true" class="h-5 w-5" />
                    </div>
                    <p class="text-sm font-semibold text-slate-900">You're all caught up</p>
                    <p class="mt-1 text-xs text-slate-500">New transaction alerts and updates will appear here.</p>
                </div>

                <!-- Notification List -->
                <ul
                    v-if="items.length"
                    class="max-h-[min(25rem,58dvh)] divide-y divide-slate-100 overflow-y-auto overscroll-contain"
                    :class="{ 'opacity-60 transition-opacity': loading }"
                    :aria-busy="loading"
                >
                    <li v-for="item in items" :key="item.id">
                        <button
                            type="button"
                            :disabled="opening || markingAll"
                            class="group relative flex w-full items-start gap-3 px-4 py-3.5 text-left transition-colors hover:bg-slate-50/90 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand-700"
                            :class="item.read ? 'bg-white' : 'bg-brand-50/45 hover:bg-brand-50/75'"
                            @click="openTransaction(item)"
                        >
                            <!-- Leading Icon -->
                            <span
                                class="mt-0.5 grid h-9 w-9 shrink-0 place-items-center rounded-full border transition-colors"
                                :class="
                                    item.read
                                        ? 'border-slate-200/80 bg-slate-50 text-slate-500'
                                        : 'border-brand-200/80 bg-brand-100/80 text-brand-900'
                                "
                                aria-hidden="true"
                            >
                                <ArrowUpRight class="h-4 w-4" />
                            </span>

                            <!-- Content -->
                            <span class="min-w-0 flex-1">
                                <span v-if="!item.read" class="sr-only">Unread.</span>

                                <span class="flex items-start justify-between gap-2">
                                    <span
                                        class="block text-sm leading-snug"
                                        :class="item.read ? 'font-medium text-slate-800' : 'font-semibold text-slate-950'"
                                    >
                                        {{ item.title }}
                                    </span>

                                    <!-- Unread Dot -->
                                    <span
                                        v-if="!item.read"
                                        class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-brand-700 ring-2 ring-brand-100"
                                        aria-hidden="true"
                                    ></span>
                                </span>

                                <span
                                    class="mt-1 inline-block max-w-full truncate rounded-md border px-2 py-0.5 font-mono text-xs font-medium"
                                    :class="
                                        item.read
                                            ? 'border-slate-200/70 bg-slate-50 text-slate-600'
                                            : 'border-brand-200/70 bg-white text-brand-900'
                                    "
                                >
                                    {{ item.transaction_label }}
                                </span>

                                <span class="mt-1.5 flex items-center gap-1.5 text-xs text-slate-500">
                                    <span class="truncate font-medium text-slate-600">{{ item.actor }}</span>
                                    <span aria-hidden="true">·</span>
                                    <time :datetime="item.created_at" :title="new Date(item.created_at).toLocaleString()" class="shrink-0">
                                        {{ formatTime(item.created_at) }}
                                    </time>
                                </span>
                            </span>
                        </button>
                    </li>
                </ul>

                <!-- Pagination Footer -->
                <div
                    v-if="page > 1 || hasMore"
                    class="flex items-center justify-between border-t border-slate-100 bg-slate-50/70 px-4 py-2.5"
                >
                    <button
                        type="button"
                        :disabled="page === 1 || loading || markingAll"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs font-semibold text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-45"
                        @click="load(page - 1)"
                    >
                        <ChevronLeft aria-hidden="true" class="h-3.5 w-3.5" />
                        <span>Newer</span>
                    </button>

                    <span class="text-[11px] font-medium text-slate-500">Page {{ page }}</span>

                    <button
                        type="button"
                        :disabled="!hasMore || loading || markingAll"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs font-semibold text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-45"
                        @click="load(page + 1)"
                    >
                        <span>Older</span>
                        <ChevronRight aria-hidden="true" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </section>
        </Transition>
    </div>
</template>
