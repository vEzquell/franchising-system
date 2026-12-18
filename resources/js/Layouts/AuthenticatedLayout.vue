<script setup>
import { ref } from 'vue'
import Sidebar from '@/Components/Sidebar.vue'
import Header from '@/Components/Header.vue'


const sidebarOpen = ref(false)
</script>

<template>
    <div class="h-dvh overflow-hidden flex bg-brand-100">

        <Sidebar
            :open="sidebarOpen"
            @close="sidebarOpen = false"
        />

        <div class="flex-1 min-h-0 min-w-0 flex flex-col">

            <Header
                @toggle-sidebar="sidebarOpen = !sidebarOpen"
            />

            <main class="page-enter flex-1 min-h-0 overflow-y-auto px-4 pt-4 md:px-6 md:pt-6">
                <slot />
            </main>
        </div>
    </div>
</template>
