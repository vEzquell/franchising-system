<script setup>
import { computed } from 'vue'
import { formatOwnerName } from '@/lib/formatOwnerName'
import { amendmentFields, amendmentVehicleLabel } from './amendmentFields'
import Field from './Field.vue'

const draft = defineModel({ type: Object, required: true })
const props = defineProps({ details: { type: Object, required: true }, errors: { type: Object, required: true } })

const targets = computed(() => ({
    owner: props.details.amendment_owners ?? [],
    vehicle: props.details.vehicles,
}))
const groups = [
    { key: 'owner', label: 'Owner details', targetLabel: 'Current owner', describe: formatOwnerName },
    { key: 'vehicle', label: 'Vehicle details', targetLabel: 'Current vehicle', describe: amendmentVehicleLabel },
]
const selected = computed(() => Object.fromEntries(groups.map(({ key }) => [
    key, targets.value[key].find(target => target.id === draft.value[`${key}_id`]),
])))

function selectTarget(group, reference) {
    draft.value[`${group}_id`] = reference
    draft.value[group] = {}
}
</script>

<template>
    <fieldset class="space-y-4 rounded-xl border border-brand-100 p-4">
        <legend class="px-1 text-sm font-semibold text-slate-800">Amendment of franchise</legend>
        <p class="text-sm text-slate-600">Select the owner or vehicle you want to amend and enter the proposed values. Leave other fields blank.</p>
        <p v-if="errors.amendment_details" role="alert" class="text-sm text-red-600">{{ errors.amendment_details }}</p>
        <section v-for="group in groups" :key="group.key" class="space-y-3 border-t border-brand-100 pt-3">
            <h3 class="text-sm font-semibold text-slate-800">{{ group.label }}</h3>
            <template v-if="targets[group.key].length">
                <Field
                    :model-value="draft[`${group.key}_id`]"
                    :name="`amendment_details.${group.key}_id`"
                    :label="group.targetLabel"
                    :options="targets[group.key].map(record => ({ value: record.id, label: group.describe(record) }))"
                    :errors="errors"
                    @update:model-value="selectTarget(group.key, $event)"
                />
                <button v-if="draft[`${group.key}_id`]" type="button" class="text-sm text-brand-900 underline" @click="selectTarget(group.key, '')">Remove {{ group.key }} changes</button>
                <p v-if="errors[`amendment_details.${group.key}`]" role="alert" class="text-sm text-red-600">{{ errors[`amendment_details.${group.key}`] }}</p>
                <div v-if="selected[group.key]" class="grid gap-3 sm:grid-cols-2">
                    <div v-for="(label, field) in amendmentFields[group.key]" :key="field">
                        <Field
                            v-model="draft[group.key][field]"
                            :name="`amendment_details.${group.key}.${field}`"
                            :label="`Proposed ${label.toLowerCase()}`"
                            :type="field === 'contact_number' ? 'tel' : 'text'"
                            :errors="errors"
                        />
                        <p v-if="selected[group.key][field]" class="mt-1 text-xs text-slate-600">Current value: {{ selected[group.key][field] }}</p>
                    </div>
                </div>
            </template>
            <p v-else class="text-sm text-slate-600">No current {{ group.key }} is recorded for this franchise.</p>
        </section>
    </fieldset>
</template>
