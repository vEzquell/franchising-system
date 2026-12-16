<script setup>
const fields = defineModel({ type: Object, required: true })
defineProps({
    prefix: { type: String, required: true },
    errors: { type: Object, default: () => ({}) },
})
</script>

<template>
    <div>
        <label :for="`${prefix}-remarks`" class="mb-1 block text-sm font-medium text-slate-700">Remarks</label>
        <textarea :id="`${prefix}-remarks`" v-model="fields.remarks" maxlength="5000" rows="2" class="w-full rounded-xl border border-brand-200 bg-white px-3 py-2 text-sm"></textarea>
        <p v-if="errors.remarks" role="alert" class="mt-1 text-xs text-red-700">{{ errors.remarks }}</p>
    </div>
</template>
