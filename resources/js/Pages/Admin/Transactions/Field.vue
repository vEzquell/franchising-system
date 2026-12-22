<script setup>
import { computed } from 'vue'

const model = defineModel()
const props = defineProps({ name: String, label: String, type: { type: String, default: 'text' }, options: Array, preserveCase: Boolean, required: Boolean, min: String, errors: { type: Object, default: () => ({}) }, idPrefix: { type: String, default: 'transaction' } })
const inputId = computed(() => props.idPrefix + '-' + props.name)
</script>
<template>
    <div>
        <label :for="inputId" class="mb-2 block text-sm font-medium text-gray-700">{{ label }}</label>
        <select v-if="options" :id="inputId" v-model="model" :required="required" :aria-invalid="!!errors[name]" :aria-describedby="inputId + '-error'" class="w-full rounded-lg border border-brand-300 bg-white px-3 py-2.5 text-sm">
            <option value="" disabled>Select {{ label.toLowerCase() }}</option>
            <option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option>
        </select>
        <textarea v-else-if="type === 'textarea'" v-uppercase :id="inputId" v-model="model" :required="required" maxlength="5000" rows="3" :aria-invalid="!!errors[name]" :aria-describedby="inputId + '-error'" class="w-full rounded-lg border border-brand-300 px-3 py-2.5 text-sm" />
        <input v-else v-uppercase :data-preserve-case="preserveCase || undefined" :id="inputId" v-model="model" :type="type" :required="required" :min="min" maxlength="5000" :aria-invalid="!!errors[name]" :aria-describedby="inputId + '-error'" class="w-full rounded-lg border border-brand-300 px-3 py-2.5 text-sm" />
        <p v-if="errors[name]" :id="inputId + '-error'" role="alert" class="mt-1 text-sm text-red-600">{{ errors[name] }}</p>
    </div>
</template>
