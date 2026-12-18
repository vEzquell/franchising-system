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
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-brand-100 to-brand-300/40 text-brand-900 ring-1 ring-inset ring-brand-700/20">
            <component :is="icon" aria-hidden="true" class="h-5 w-5" />
        </span>
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 :id="titleId" class="text-xl font-bold tracking-tight text-brand-900 uppercase sm:text-2xl">{{ title }}</h1>
                <span v-if="count != null" class="rounded-full bg-brand-100 px-2.5 py-0.5 text-xs font-bold tabular-nums text-brand-900">{{ count }}</span>
            </div>
            <p v-if="$slots.default" class="mt-0.5 text-sm text-slate-500"><slot /></p>
        </div>
    </div>
</template>
