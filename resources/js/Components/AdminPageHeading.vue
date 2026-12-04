<script setup>
defineProps({
    title: { type: String, required: true },
    titleId: String,
    icon: { type: [Object, Function], required: true },
    count: Number,
})
</script>

<template>
    <div class="flex min-w-0 items-start gap-3.5">
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-[#E3F2FD] to-[#90CAF9]/40 text-[#0D47A1] ring-1 ring-inset ring-[#2196F3]/20">
            <component :is="icon" aria-hidden="true" class="h-5 w-5" />
        </span>
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 :id="titleId" class="text-xl font-bold tracking-tight text-[#0D47A1] sm:text-2xl">{{ title }}</h1>
                <span v-if="count != null" class="rounded-full bg-[#E3F2FD] px-2.5 py-0.5 text-xs font-bold tabular-nums text-[#0D47A1]">{{ count }}</span>
            </div>
            <p v-if="$slots.default" class="mt-0.5 text-sm text-slate-500"><slot /></p>
        </div>
    </div>
</template>
