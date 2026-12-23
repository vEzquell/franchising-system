<script setup>
import { computed } from 'vue'
import { formatOwnerName } from '@/lib/formatOwnerName'
import { amendmentFields } from './amendmentFields'
import Field from './Field.vue'

const draft = defineModel({ type: Object, required: true })
const props = defineProps({ details: { type: Object, required: true }, errors: { type: Object, required: true } })

const owners = computed(() => props.details.amendment_owners ?? [])
const ownerOptions = computed(() => owners.value.map(owner => ({ value: owner.id, label: formatOwnerName(owner) })))
const selectedOwner = computed(() => owners.value.find(owner => owner.id === draft.value.owner_id))

function selectOwner(reference) {
    draft.value.owner_id = reference
    draft.value.owner = {}
}
</script>

<template>
    <fieldset class="space-y-4 rounded-xl border border-brand-100 p-4">
        <legend class="px-1 text-sm font-semibold text-slate-800">Amendment of franchise</legend>
        <p class="text-sm text-slate-600">Select the current owner and enter the proposed changes. Leave other fields blank.</p>
        <p v-if="errors.amendment_details" role="alert" class="text-sm text-red-600">{{ errors.amendment_details }}</p>
        <section class="space-y-3 border-t border-brand-100 pt-3">
            <h3 class="text-sm font-semibold text-slate-800">Owner details</h3>
            <template v-if="owners.length">
                <Field
                    :model-value="draft.owner_id"
                    name="amendment_details.owner_id"
                    label="Current owner"
                    :options="ownerOptions"
                    :errors="errors"
                    @update:model-value="selectOwner"
                />
                <button v-if="draft.owner_id" type="button" class="text-sm text-brand-900 underline" @click="selectOwner('')">Remove owner changes</button>
                <p v-if="errors['amendment_details.owner']" role="alert" class="text-sm text-red-600">{{ errors['amendment_details.owner'] }}</p>
                <div v-if="selectedOwner" class="grid gap-3 sm:grid-cols-2">
                    <div v-for="(label, field) in amendmentFields.owner" :key="field">
                        <Field
                            v-model="draft.owner[field]"
                            :name="`amendment_details.owner.${field}`"
                            :label="`Proposed ${label.toLowerCase()}`"
                            :type="field === 'contact_number' ? 'tel' : 'text'"
                            :errors="errors"
                        />
                        <p v-if="selectedOwner[field]" class="mt-1 text-xs text-slate-600">Current value: {{ selectedOwner[field] }}</p>
                    </div>
                </div>
            </template>
            <p v-else class="text-sm text-slate-600">No current owner is recorded for this franchise.</p>
        </section>
    </fieldset>
</template>
