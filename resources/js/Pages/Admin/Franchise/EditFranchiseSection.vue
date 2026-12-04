<script setup>
import { computed, inject, nextTick, ref } from 'vue'
import { Car, UserRound, X } from 'lucide-vue-next'
import http from '@/lib/http'

const emit = defineEmits(['saved'])
const route = inject('route')
const dialog = ref(null)
const section = ref('owner')
const form = ref({})
const errors = ref({})
const errorMessage = ref('')
const saving = ref(false)
let recordId
let franchiseReference

const sections = {
    owner: {
        title: 'Edit current owner',
        icon: UserRound,
        routeName: 'franchise.details.owner.update',
        fields: [
            { name: 'first_name', label: 'First name', max: 50, required: true },
            { name: 'last_name', label: 'Last name', max: 50, required: true },
            { name: 'middle_name', label: 'Middle name', max: 50 },
            { name: 'suffix', label: 'Suffix', max: 20 },
            { name: 'address', label: 'Address', max: 255, wide: true },
            { name: 'contact_number', label: 'Contact number', max: 20, type: 'tel' },
            { name: 'started_at', label: 'Owner since', type: 'date', required: true },
        ],
    },
    vehicle: {
        title: 'Edit current vehicle',
        icon: Car,
        routeName: 'franchise.details.vehicle.update',
        fields: [
            { name: 'make_type', label: 'Make / type', max: 50, required: true, wide: true },
            { name: 'plate_number', label: 'Plate number', max: 20 },
            { name: 'motor_number', label: 'Motor number', max: 100 },
            { name: 'chassis_number', label: 'Chassis number', max: 100, wide: true },
        ],
    },
}
const editor = computed(() => sections[section.value])

async function show(sectionName, record, reference) {
    section.value = sectionName
    recordId = record.id
    franchiseReference = reference
    const values = sectionName === 'owner' ? { ...record.owner, started_at: record.started_at?.slice(0, 10) } : record
    form.value = Object.fromEntries(editor.value.fields.map(({ name }) => [name, values[name] ?? '']))
    errors.value = {}
    errorMessage.value = ''
    await nextTick()
    dialog.value.showModal()
}

function close() {
    if (!saving.value) dialog.value.close()
}

async function save() {
    if (saving.value) return
    saving.value = true
    errors.value = {}
    errorMessage.value = ''
    try {
        const { data } = await http.patch(route(editor.value.routeName, [franchiseReference, recordId]), form.value)
        dialog.value.close()
        emit('saved', section.value, recordId, data.record)
    } catch (error) {
        const status = error.response?.status
        if (status === 422) {
            errors.value = error.response.data.errors ?? {}
        } else if (status === 404) {
            errorMessage.value = 'This record is no longer current. Reopen the Franchise view to see the latest details.'
        } else if (status === 403) {
            errorMessage.value = 'You do not have permission to edit this record.'
        } else {
            errorMessage.value = 'Unable to save changes. Please try again.'
        }
    } finally {
        saving.value = false
    }
}

defineExpose({ show })
</script>

<template>
    <dialog
        ref="dialog"
        aria-labelledby="franchise-section-editor-title"
        class="fixed inset-0 m-auto max-h-[calc(100dvh-1rem)] w-[calc(100%-1rem)] max-w-lg overflow-y-auto rounded-2xl border border-slate-200/80 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/45 backdrop:backdrop-blur-xs sm:max-h-[calc(100dvh-3rem)] sm:w-[calc(100%-3rem)]"
        @cancel.prevent="close"
        @keydown.esc.stop.prevent="close"
    >
        <header class="sticky top-0 z-10 flex items-center justify-between gap-3 border-b border-slate-100 bg-white px-5 py-4 sm:px-6">
            <div class="flex items-center gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-[#0D47A1]">
                    <component :is="editor.icon" aria-hidden="true" class="h-4 w-4" />
                </span>
                <h2 id="franchise-section-editor-title" class="text-lg font-bold tracking-tight">{{ editor.title }}</h2>
            </div>
            <button type="button" :disabled="saving" aria-label="Close edit dialog" class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-blue-600 disabled:opacity-50" @click="close">
                <X aria-hidden="true" class="h-5 w-5" />
            </button>
        </header>

        <form @submit.prevent="save">
            <fieldset :disabled="saving" class="grid gap-4 px-5 py-5 sm:grid-cols-2 sm:px-6">
                <div v-for="(field, index) in editor.fields" :key="field.name" :class="{ 'sm:col-span-2': field.wide }">
                    <label :for="`franchise-edit-${field.name}`" class="mb-1.5 block text-sm font-medium text-slate-700">{{ field.label }}</label>
                    <input
                        :id="`franchise-edit-${field.name}`"
                        v-model="form[field.name]"
                        :type="field.type ?? 'text'"
                        :required="field.required"
                        :maxlength="field.max"
                        :autofocus="index === 0"
                        :aria-invalid="!!errors[field.name]"
                        :aria-describedby="errors[field.name] ? `franchise-edit-${field.name}-error` : undefined"
                        class="w-full min-w-0 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm focus:border-blue-500 focus:outline-2 focus:outline-blue-200 disabled:opacity-60"
                    />
                    <p v-if="errors[field.name]" :id="`franchise-edit-${field.name}-error`" role="alert" class="mt-1.5 text-sm text-red-700">{{ errors[field.name][0] }}</p>
                </div>
            </fieldset>
            <p v-if="errorMessage" role="alert" class="mx-5 mb-4 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 sm:mx-6">{{ errorMessage }}</p>
            <footer class="sticky bottom-0 flex flex-wrap justify-end gap-2 border-t border-slate-100 bg-white px-5 py-4 sm:px-6">
                <button type="button" :disabled="saving" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="close">Cancel</button>
                <button type="submit" :disabled="saving" class="rounded-lg bg-[#0D47A1] px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 disabled:opacity-50">{{ saving ? 'Saving…' : 'Save changes' }}</button>
            </footer>
        </form>
    </dialog>
</template>
