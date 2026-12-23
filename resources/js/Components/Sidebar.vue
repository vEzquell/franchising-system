
<script setup>
import { Link, usePage } from '@inertiajs/vue3'
import { computed, inject, ref, watch } from 'vue'

import {
    LayoutDashboard,
    FileText,
    Tags,
    Users,
    Settings,
    LogOut,
    X,
    ChevronDown,
    ChevronRight,
    ShieldCheck,
    Shield,
    Route,
} from 'lucide-vue-next'

// Props
defineProps({
    open: {
        type: Boolean,
        default: false,
    },
})

const page = usePage()
const auth = computed(() => page.props.auth ?? {})

const isSuperAdmin = computed(
    () => auth.value.isSuperAdmin === true
)

const permissions = computed(
    () => auth.value.permissions ?? []
)

const can = (permission) => {
    if (isSuperAdmin.value) {
        return true
    }

    return permissions.value.includes(permission)
}

// Emits
const emit = defineEmits(['close'])

// Ziggy route helper
const route = inject('route')

if (typeof route !== 'function') {
    throw new Error(
        'Ziggy route helper is not available. Register ZiggyVue in app.ts.'
    )
}

const canOpen = menu => route().has(menu.routeName) && can(menu.permission)

const menus = computed(() => [
    {
        name: 'Dashboard',
        routeName: 'dashboard',
        icon: LayoutDashboard,
        permission: 'view dashboard',
    },
    {
        name: 'Franchises',
        routeName: 'franchise.index',
        icon: FileText,
        permission: 'view franchise',
    },
    {
        name: 'Stickers',
        icon: Tags,
        children: [
            {
                name: 'Sticker Management',
                routeName: 'stickers.index',
                icon: Tags,
                permission: 'view stickers',
            },
            {
                name: 'Sticker Transactions',
                routeName: 'transactions.stickers',
                icon: FileText,
                permission: 'view transactions',
            },
        ].filter(canOpen),
    },
    {
        name: 'Transactions',
        routeName: 'transactions.index',
        icon: FileText,
        permission: 'view transactions',
    },
    {
        name: 'Ownership',
        routeName: 'ownerships.index',
        icon: FileText,
        permission: 'view ownerships',
    },
    {
        name: 'Owners',
        routeName: 'owners.index',
        icon: Users,
        permission: 'view owners',
    },
    {
        name: 'Liners',
        routeName: 'liners.index',
        icon: Route,
        permission: 'view liners',
    },
    {
        name: 'User Management',
        routeName: 'users',
        icon: Users,
        permission: 'view users',
    },
    {
        name: 'Role Management',
        routeName: 'roles.index',
        icon: Shield,
        permission: 'view roles',
    },
    {
        name: 'Permission Management',
        routeName: 'permissions.index',
        icon: ShieldCheck,
        permission: 'view permissions',
    },
    {
        name: 'Settings',
        routeName: 'settings',
        icon: Settings,
        permission: 'view settings',
    },
].filter(menu => menu.children ? menu.children.length > 0 : canOpen(menu)))

const activeMenu = computed(() => {
    const ziggy = page.props.ziggy
    const location = new URL(page.url, ziggy.url)
    const currentRoute = route(undefined, undefined, undefined, { ...ziggy, location }).current()
    if (!currentRoute) return undefined

    const links = menus.value.flatMap(menu => menu.children ?? [menu])
    const exactMatch = links.find(({ routeName }) => routeName === currentRoute)
    if (exactMatch) return exactMatch.routeName

    return links
        .filter(({ routeName }) => currentRoute.startsWith(routeName.replace(/\.index$/, '') + '.'))
        .sort((first, second) => second.routeName.length - first.routeName.length)[0]?.routeName
})

const stickerMenuStorageKey = 'franchising.sidebar.stickers'
const stickerMenuState = ref(globalThis.sessionStorage?.getItem(stickerMenuStorageKey) ?? null)
const stickersExpanded = computed(() => stickerMenuState.value === 'open')

function setStickersExpanded(expanded) {
    stickerMenuState.value = expanded ? 'open' : 'closed'
    globalThis.sessionStorage?.setItem(stickerMenuStorageKey, stickerMenuState.value)
}

watch(activeMenu, current => {
    if (stickerMenuState.value === null && ['stickers.index', 'transactions.stickers'].includes(current)) {
        setStickersExpanded(true)
    }
}, { immediate: true })

// Close sidebar
const closeSidebar = () => {
    emit('close')
}
</script>

<template>
    <!-- Mobile Dark Overlay -->
    <Transition
        enter-active-class="transition-opacity duration-300"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="transition-opacity duration-300"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div
            v-if="open"
            class="fixed inset-0 bg-black/50 z-40 lg:hidden backdrop-blur-[2px]"
            @click="closeSidebar"
        ></div>
    </Transition>

    <!-- Sidebar -->
    <aside
        class="
            fixed lg:static
            inset-y-0 left-0
            z-50
            w-72 lg:w-64
            h-dvh lg:h-screen
            bg-brand-900
            text-white
            flex flex-col
            shrink-0
            shadow-2xl lg:shadow-none
            transition-transform duration-300 ease-in-out
            lg:translate-x-0
        "
        :class="open ? 'translate-x-0' : '-translate-x-full'"
    >
        <!-- Sidebar Header -->
        <div
            class="h-[76px] flex items-center justify-between
                   px-5 border-b border-white/10 shrink-0"
        >
            <!-- Logo + Title -->
            <div class="flex items-center gap-3 min-w-0">
                <div
                    class="w-10 h-10 bg-white rounded-xl p-1
                           flex items-center justify-center
                           shrink-0 shadow-sm"
                >
                    <img
                        :src="'/assets/sc_logo.png'"
                        alt="City Seal"
                        class="w-full h-full object-contain"
                    />
                </div>

                <div class="min-w-0">
                    <h1
                        class="font-bold text-[13px]
                               leading-tight tracking-tight"
                    >
                        Franchising Office
                    </h1>

                    <p
                        class="text-[10px] text-brand-300
                               mt-0.5 font-medium tracking-wide"
                    >
                        Management System
                    </p>
                </div>
            </div>

            <!-- Mobile Close Button -->
            <button
                type="button"
                @click="closeSidebar"
                aria-label="Close sidebar"
                class="lg:hidden p-2 rounded-lg
                       text-brand-100 hover:bg-white/10
                       hover:text-white transition-colors"
            >
                <X class="w-5 h-5" />
            </button>
        </div>

        <!-- Navigation -->
        <nav
            aria-label="Main navigation"
            class="flex-1 overflow-y-auto min-h-0 px-3 py-5"
        >
            <!-- Section Label -->
            <p
                class="px-3 mb-3 text-[10px] font-semibold
                       uppercase tracking-[0.18em]
                       text-brand-300/80"
            >
                Main Menu
            </p>

            <ul class="space-y-1">
                <li v-for="menu in menus" :key="menu.routeName ?? menu.name">
                    <button
                        v-if="menu.children"
                        type="button"
                        :aria-expanded="stickersExpanded"
                        aria-controls="sticker-sidebar-links"
                        class="group flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-brand-100 transition-colors hover:bg-white/10 hover:text-white"
                        @click="setStickersExpanded(!stickersExpanded)"
                    >
                        <component :is="menu.icon" aria-hidden="true" class="size-[18px] shrink-0 text-brand-300 group-hover:text-white" />
                        <span class="flex-1">{{ menu.name }}</span>
                        <ChevronDown aria-hidden="true" class="size-4 shrink-0 transition-transform" :class="{ 'rotate-180': stickersExpanded }" />
                    </button>

                    <div v-show="!menu.children || stickersExpanded"
                         :id="menu.children ? 'sticker-sidebar-links' : undefined"
                         :class="{ 'mt-1 ml-5 space-y-1 border-l border-white/15 pl-2': menu.children }">
                        <Link
                            v-for="link in menu.children ?? [menu]"
                            :key="link.routeName"
                            :href="route(link.routeName)"
                            :aria-current="activeMenu === link.routeName ? 'page' : undefined"
                            class="group relative flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-all duration-200"
                            :class="activeMenu === link.routeName
                                ? 'bg-brand-500 text-brand-950 shadow-lg shadow-brand-950/30'
                                : 'text-brand-100 hover:bg-white/10 hover:text-white'"
                            @click="closeSidebar"
                        >
                            <span v-if="activeMenu === link.routeName" aria-hidden="true"
                                  class="absolute top-1/2 left-0 h-6 w-1 -translate-y-1/2 rounded-r-full bg-brand-950"></span>
                            <component
                                :is="link.icon"
                                aria-hidden="true"
                                class="size-[18px] shrink-0"
                                :class="activeMenu === link.routeName ? 'text-brand-950' : 'text-brand-300 group-hover:text-white'"
                            />
                            <span class="flex-1 truncate">{{ link.name }}</span>
                            <ChevronRight v-if="activeMenu === link.routeName" aria-hidden="true" class="size-4 shrink-0 text-brand-950" />
                        </Link>
                    </div>
                </li>
            </ul>
        </nav>

        <!-- Bottom Section -->
        <div
            class="shrink-0 border-t border-white/10
                   px-3 pt-4 pb-5 space-y-3"
        >
            <!-- Logout -->
            <Link
                :href="route('logout')"
                method="post"
                as="button"
                class="
                    w-full
                    flex items-center justify-center gap-2.5
                    px-4 py-2.5
                    rounded-xl
                    bg-red-500/10
                    border border-red-400/20
                    text-red-200
                    hover:bg-red-500
                    hover:text-white
                    hover:border-red-500
                    transition-all duration-200
                    text-sm font-medium
                "
            >
                <LogOut class="w-[18px] h-[18px]" />

                <span>Logout</span>
            </Link>

            <!-- Copyright -->
            <p
                class="text-center text-[10px]
                       text-brand-300/70"
            >
                © {{ new Date().getFullYear() }}
                Franchising Office
            </p>
        </div>
    </aside>
</template>
