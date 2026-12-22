<script setup>
import { computed, inject, ref } from 'vue'
import { Printer, X } from 'lucide-vue-next'
import http from '@/lib/http'
import Field from './Field.vue'

const route = inject('route')
const dialog = ref(null)
const transaction = ref(null)
const details = ref({})
const errors = ref({})
const errorMessage = ref('')
const loading = ref(false)
const saving = ref(false)
const savedDetails = ref(null)
const showPreview = ref(false)
const previewUrl = computed(() => transaction.value ? route('transactions.certificate.preview', transaction.value.id) : '')
const fields = [
    { key: 'ttfo_number', label: 'TTFO number' },
    { key: 'or_number', label: 'O.R. number and amount' },
    { key: 'date_issued', label: 'Date issued', type: 'date' },
    { key: 'expiration_date', label: 'Date expired', type: 'date' },
    { key: 'sp_resolution_number', label: 'SP resolution number' },
    { key: 'sp_resolution_approved_date', label: 'SP resolution approval date', type: 'date' },
    { key: 'entered_and_controlled_date', label: 'Date entered and controlled', type: 'date' },
]

async function show(record) {
    transaction.value = record
    details.value = {}
    errors.value = {}
    errorMessage.value = ''
    savedDetails.value = null
    showPreview.value = false
    loading.value = true
    if (!dialog.value.open) dialog.value.showModal()

    try {
        const { data } = await http.get(route('transactions.certificate.details', record.id), { timeout: 15000 })
        details.value = data.details
        savedDetails.value = data.has_certificate ? { ...data.details } : null
        showPreview.value = data.has_certificate
    } catch (error) {
        errorMessage.value = 'Could not load the certificate details.'
    } finally {
        loading.value = false
    }
}

async function save() {
    if (loading.value || saving.value) return
    saving.value = true
    errors.value = {}
    errorMessage.value = ''

    try {
        const { data } = await http.patch(route('transactions.certificate.update', transaction.value.id), details.value)
        details.value = data.details
        savedDetails.value = { ...data.details }
        showPreview.value = true
    } catch (error) {
        errors.value = error.response?.data?.errors ?? {}
        errorMessage.value = Object.keys(errors.value).length
            ? 'Check the highlighted certificate fields.'
            : 'Could not save the certificate details.'
    } finally {
        saving.value = false
    }
}

function cancel() {
    if (loading.value || saving.value) return
    if (savedDetails.value && !showPreview.value) {
        details.value = { ...savedDetails.value }
        errors.value = {}
        errorMessage.value = ''
        showPreview.value = true
    } else {
        dialog.value.close()
    }
}

defineExpose({ show })
</script>

<template>
    <dialog ref="dialog" aria-labelledby="certificate-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] overflow-y-auto p-0" :class="showPreview ? 'max-w-5xl' : 'max-w-2xl'" @cancel.prevent="cancel">
        <header class="admin-panel-header flex items-start justify-between gap-4">
            <div>
                <h2 id="certificate-title" class="text-lg font-bold text-brand-900">{{ showPreview ? 'Franchise certificate preview' : 'Franchise certificate details' }}</h2>
                <p class="mt-1 text-sm text-slate-600">{{ transaction?.franchise?.franchise_number }}</p>
            </div>
            <button type="button" class="admin-page-button" aria-label="Close certificate" :disabled="loading || saving" @click="dialog.close()">
                <X aria-hidden="true" class="size-4" />
            </button>
        </header>

        <p v-if="loading" role="status" class="p-5 text-sm text-slate-600">Loading certificate details…</p>
        <div v-else-if="showPreview">
            <iframe :src="previewUrl" title="Franchise certificate PDF" class="h-[65dvh] w-full border-0"></iframe>
            <footer class="flex flex-wrap justify-end gap-2 border-t border-brand-100 bg-slate-50 p-4">
                <button type="button" class="admin-page-button" @click="showPreview = false">Edit details</button>
                <a :href="previewUrl" target="_blank" rel="noopener" class="admin-primary-button">
                    <Printer aria-hidden="true" class="size-4" /> Open PDF to print
                </a>
            </footer>
        </div>
        <div v-else-if="!Object.keys(details).length && errorMessage" class="space-y-3 p-5">
            <p role="alert" class="text-sm text-red-700">{{ errorMessage }}</p>
            <button type="button" class="admin-page-button" @click="show(transaction)">Retry</button>
        </div>
        <form v-else @submit.prevent="save">
            <fieldset :disabled="saving" class="grid gap-4 p-5 sm:grid-cols-2">
                <p v-if="errorMessage" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-700 sm:col-span-2">{{ errorMessage }}</p>
                <Field v-for="field in fields" :key="field.key" v-model="details[field.key]" :name="field.key" :label="field.label"
                    :type="field.type" :errors="errors" id-prefix="certificate" required />
            </fieldset>
            <footer class="flex flex-wrap justify-end gap-2 border-t border-brand-100 bg-slate-50 p-4">
                <button type="button" class="admin-page-button" :disabled="saving" @click="cancel">Cancel</button>
                <button type="submit" class="admin-primary-button" :disabled="saving">{{ saving ? 'Saving…' : 'Save and preview' }}</button>
            </footer>
        </form>
    </dialog>
</template>
