<script setup>
    import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
    import { X } from 'lucide-vue-next'
    import http from '@/lib/http'
    import FranchiseSelect from './FranchiseSelect.vue'
    import ReportFields from './ReportFields.vue'
    import Attachments from './Attachments.vue'
    import RenewalDetails from './RenewalDetails.vue'

    const open = defineModel('open', { type: Boolean, default: false })
    const props = defineProps({
        initialFranchise: { type: Object, default: null },
        attachmentLimits: { type: Object, required: true },
    })
    const transactionTypes = [
        { value: 'renewal', label: 'Renewal' },
        { value: 'substitution', label: 'Substitution' },
        { value: 'transfer', label: 'Transfer' },
        { value: 'amendment', label: 'Amendment' },
        { value: 'sticker', label: 'Sticker' },
        { value: 'renewal_transfer', label: 'Renewal & Transfer', types: ['renewal', 'transfer'] },
        { value: 'renewal_amendment', label: 'Renewal & Amendment', types: ['renewal', 'amendment'] },
        { value: 'renewal_substitution', label: 'Renewal & Substitution', types: ['renewal', 'substitution'] },
        { value: 'transfer_amendment', label: 'Transfer & Amendment', types: ['transfer', 'amendment'] },
        { value: 'transfer_substitution', label: 'Transfer & Substitution', types: ['transfer', 'substitution'] },
        { value: 'substitution_amendment', label: 'Substitution & Amendment', types: ['substitution', 'amendment'] },
        { value: 'renewal_subst_transfer', label: 'Renewal, Substitution & Transfer', types: ['renewal', 'substitution', 'transfer'] },
        { value: 'renewal_subst_amendment', label: 'Renewal, Substitution & Amendment', types: ['renewal', 'substitution', 'amendment'] },
    ]

    const attachment_requirements = {
        renewal: [
            'mtop_application_form',
            'cedula',
            'probational_authority',
            'inspection_form',
            'certificate_of_roadworthiness',
            'original_franchise_certificate',
            'LTO_OR_CR',
            'brgy_certificate',
            'toda_certificate',
            'police_clearance',
            'medical_certificate',
            'drivers_license',
            'government_id',
            'insurance_policy',
            '4_sides_photo_of_vehicle',
            'sketch_map_of_garage',
            'picture_of_garage',
        ],
        sticker: [
            'sticker_application_form',
            'inspection_form',
            'original_franchise_certificate',
            'LTO_OR_CR_Authorization',
            'cedula',
            'toda_certificate',
            'drivers_license',
            'government_id',
        ],
        transfer: [
            'application_form',
            'original_franchise_certificate',
            'probational_authority',
            'inspection_form',
            'certificate_of_roadworthiness',
            'LTO_OR_CR',
            'valid_government_id_previous_owner',
            'deed_of_conveyance',
        ],
        substitution: [
            'application_form',
            'original_franchise_certificate',
            'probational_authority',
            'inspection_form',
            'certificate_of_roadworthiness',
            'LTO_OR_CR_Authorization',
            'insurance_policy',
            '4_sides_photo_of_vehicle',
        ],
    }
    const emit = defineEmits(['created'])
    const route = inject('route')
    const dialog = ref(null)
    const typeDialog = ref(null)
    const stepPanel = ref(null)
    const typePanel = ref(null)
    const step = ref(1)
    const franchise = ref(null)
    const selectedTypeValue = ref('')
    const selectedType = computed(() => transactionTypes.find(type => type.value === selectedTypeValue.value))
    const files = ref([])
    const reportFields = ref({})
    const renewalDetails = ref(null)
    const renewalFields = ref({})
    const loadingRenewal = ref(false)
    const renewalError = ref('')
    const isRenewal = computed(() => selectedTypeValue.value === 'renewal')
    const renewalFranchiseId = computed(() => open.value && isRenewal.value ? franchise.value?.id : null)
    let renewalRequest
    const errors = ref({})
    const errorMessage = ref('')
    const saving = ref(false)
    const stepLabels = ['Transaction type', 'Franchise']
    const typeError = computed(() => errors.value['filings.0.transaction_type'] ?? errors.value['filings.0'])

    const requiredAttachments = computed(() => {
        const type = selectedType.value
        if (!type) return []

        const types = type.types ?? [type.value]

        return [...new Set(types.flatMap(value => attachment_requirements[value] ?? []))]
            .map(key => ({ key, label: attachmentLabel(key) }))
    })

    function attachmentLabel(requirement) {
        return requirement.replaceAll('_', ' ').replace(/\b[a-z]/g, letter => letter.toUpperCase())
    }

    async function loadRenewalDetails() {
        renewalRequest?.abort()
        renewalDetails.value = null
        renewalFields.value = { ttfo_number: '', plate_number: '', mv_file_no: '' }
        errors.value = Object.fromEntries(Object.entries(errors.value).filter(([field]) => !field.startsWith('filings.0.renewal_details.')))
        renewalError.value = ''
        loadingRenewal.value = false

        const franchiseId = renewalFranchiseId.value
        if (!franchiseId) return

        const request = new AbortController()
        renewalRequest = request
        loadingRenewal.value = true
        try {
            const { data } = await http.get(route('transactions.renewal-details', franchiseId), { signal: request.signal })
            if (!request.signal.aborted) renewalDetails.value = data
        } catch {
            if (!request.signal.aborted) renewalError.value = 'Unable to load the current renewal details.'
        } finally {
            if (!request.signal.aborted) loadingRenewal.value = false
        }
    }

    watch(renewalFranchiseId, loadRenewalDetails)
    onBeforeUnmount(() => renewalRequest?.abort())

    watch(requiredAttachments, requirements => {
        const keys = new Set(requirements.map(requirement => requirement.key))
        files.value = files.value.filter(file => keys.has(file.requirementKey))
    })

    watch(open, async value => {
        await nextTick()
        if (value) {
            step.value = 1
            franchise.value = props.initialFranchise
            selectedTypeValue.value = ''
            files.value = []
            reportFields.value = {}
            errors.value = {}
            errorMessage.value = ''
            if (!dialog.value.open) dialog.value.showModal()
            await nextTick()
            stepPanel.value?.querySelector('select')?.focus()
        } else {
            dialog.value.close()
            typeDialog.value.close()
        }
    })

    function close() {
        if (!saving.value) open.value = false
    }

    async function goToStep(destination) {
        const previous = step.value
        const openingTypeDialog = destination > stepLabels.length
        if (openingTypeDialog) {
            const typeValue = selectedType.value?.value
            if (!typeValue) return
            reportFields.value[typeValue] ??= { remarks: '' }
        }
        step.value = destination
        await nextTick()
        if (!open.value) return
        if (openingTypeDialog) {
            if (previous <= stepLabels.length) {
                dialog.value.close()
                typeDialog.value.showModal()
            }
            typePanel.value?.focus()
        } else {
            if (previous > stepLabels.length) {
                typeDialog.value.close()
                dialog.value.showModal()
            }
            stepPanel.value?.focus()
        }
    }

    const activeFieldErrors = computed(() => {
        const prefix = 'filings.0.'
        return Object.fromEntries(Object.entries(errors.value)
            .filter(([key]) => key.startsWith(prefix))
            .map(([key, message]) => [key.slice(prefix.length), message]))
    })

    async function submit() {
        if (saving.value || !selectedType.value) return
        if (step.value === 1 || (step.value === 2 && franchise.value)) {
            await goToStep(step.value + 1)
            return
        }
        if (!franchise.value || (isRenewal.value && !renewalDetails.value)) return
        errors.value = {}
        errorMessage.value = ''
        const payload = new FormData()
        payload.append('franchise_id', franchise.value.id)
        const prefix = 'filings[0]'
        payload.append(`${prefix}[transaction_type]`, selectedType.value.value)
        Object.entries(reportFields.value[selectedType.value.value]).forEach(([field, value]) => {
            payload.append(`${prefix}[${field}]`, value)
        })
        if (isRenewal.value && renewalDetails.value.can_edit_missing) {
            const { ttfo_number, plate_number, mv_file_no } = renewalFields.value
            const fields = { ttfo_number: ttfo_number.trim(), plate_number: plate_number.trim(), mv_file_no: mv_file_no.trim() }

            for (const [field, value] of Object.entries(fields)) {
                if (value) payload.append(`${prefix}[renewal_details][${field}]`, value)
            }
            if (fields.plate_number || fields.mv_file_no) {
                payload.append(`${prefix}[renewal_details][vehicle_id]`, renewalDetails.value.vehicles[0].id)
            }
        }
        files.value.forEach(({ document_name, file }, index) => {
            const attachment = `${prefix}[attachments][${index}]`
            payload.append(`${attachment}[document_name]`, document_name)
            payload.append(`${attachment}[file]`, file)
        })

        saving.value = true
        try {
            const { data } = await http.post(route('transactions.file'), payload)
            open.value = false
            emit('created', data.count)
        } catch (error) {
            if (error.response?.status === 422) {
                errors.value = Object.fromEntries(Object.entries(error.response.data.errors ?? {}).map(([field, messages]) => [field, messages[0]]))
                if (errors.value.franchise_id) await goToStep(2)
                else if (typeError.value) await goToStep(1)
                errorMessage.value = errors.value.filings ?? 'Check the highlighted fields and try again.'
            } else if (error.response?.status === 413) {
                errorMessage.value = 'The upload is too large. Use smaller files and try again.'
            } else {
                errorMessage.value = 'Unable to submit the transaction. Please try again.'
            }
        } finally {
            saving.value = false
        }
    }
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" aria-labelledby="transaction-flow-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto p-6" @cancel.prevent="close">
            <form class="space-y-4" @submit.prevent="submit">
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <p class="text-xs text-gray-500">Step {{ step }} of {{ stepLabels.length }}</p>
                        <h2 id="transaction-flow-title" class="text-lg font-bold text-[#0D47A1]">Add Transaction</h2>
                    </div>
                    <button type="button" :disabled="saving" aria-label="Close transaction" class="rounded-lg p-2 hover:bg-blue-50 disabled:opacity-50" @click="close"><X class="h-5 w-5" /></button>
                </div>

                <p v-if="errorMessage" role="alert" class="text-sm text-red-600">{{ errorMessage }}</p>
                <fieldset ref="stepPanel" tabindex="-1" :disabled="saving" class="space-y-3">
                    <legend class="mb-2 text-sm font-semibold text-gray-800">{{ stepLabels[step - 1] }}</legend>
                    <template v-if="step === 1">
                        <select
                            v-model="selectedTypeValue"
                            aria-label="Transaction type"
                            class="w-full rounded-xl border border-blue-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-800 focus:border-blue-500 focus:outline-2 focus:outline-blue-200 disabled:opacity-60"
                        >
                            <option value="" disabled>Select a transaction type</option>
                            <option v-for="type in transactionTypes" :key="type.value" :value="type.value">{{ type.label }}</option>
                        </select>
                        <p v-if="typeError" role="alert" class="text-sm text-red-600">{{ typeError }}</p>
                    </template>
                    <FranchiseSelect v-else-if="step === 2 && open" v-model="franchise" :error="errors.franchise_id" />
                </fieldset>
                <div class="flex justify-end gap-3 border-t border-blue-50 pt-4">
                    <button type="button" class="admin-page-button" @click="close">Cancel</button>
                    <button v-if="step === 2" type="button" class="admin-page-button" @click="goToStep(1)">Back</button>
                    <button type="submit" :disabled="!selectedType || (step === 2 && !franchise)" class="admin-primary-button">Next</button>
                </div>
            </form>
        </dialog>
        <dialog ref="typeDialog" aria-labelledby="type-filing-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-xl overflow-y-auto p-0" @cancel.prevent="close">
            <form v-if="step === 3 && selectedType" class="space-y-4" @submit.prevent="submit">
                <header class="admin-panel-header flex items-center justify-between gap-3">
                    <div>
                        <h2 id="type-filing-title" class="text-lg font-bold text-[#0D47A1]">{{ selectedType.label }} filing</h2>
                        <p class="mt-1 text-sm text-slate-600">{{ franchise?.franchise_number }}</p>
                    </div>
                    <button type="button" :disabled="saving" aria-label="Close filing" class="rounded-xl p-2 text-slate-500 hover:bg-blue-50" @click="close"><X aria-hidden="true" class="h-5 w-5" /></button>
                </header>
                <fieldset ref="typePanel" tabindex="-1" :disabled="saving" class="space-y-4 px-5 sm:px-6">
                    <p v-if="errorMessage" role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ errorMessage }}</p>
                    <template v-if="isRenewal">
                        <p v-if="loadingRenewal" role="status" class="text-sm text-slate-600">Loading renewal details...</p>
                        <p v-else-if="renewalError" role="alert" class="text-sm text-red-700">{{ renewalError }}</p>
                        <RenewalDetails v-else-if="renewalDetails" v-model="renewalFields" :details="renewalDetails" :errors="activeFieldErrors" />
                        <button v-if="renewalError || Object.keys(activeFieldErrors).some(field => field.startsWith('renewal_details.'))" type="button" class="text-sm font-semibold text-[#0D47A1] underline" @click="loadRenewalDetails">Refresh renewal details</button>
                    </template>
                    <ReportFields v-model="reportFields[selectedType.value]" prefix="filing-report" :errors="activeFieldErrors" />
                    <Attachments
                        v-if="requiredAttachments.length"
                        v-model="files"
                        :show-other-attachments="false"
                        :requirements="requiredAttachments"
                        :errors="activeFieldErrors"
                        :max-name-length="191"
                        :max-files="attachmentLimits.files"
                        :max-total-megabytes="attachmentLimits.totalMegabytes"
                    />
                </fieldset>
                <footer class="flex flex-wrap justify-end gap-2 border-t border-blue-100 bg-slate-50 px-5 py-4 sm:px-6">
                    <button type="button" :disabled="saving" class="admin-page-button" @click="goToStep(step - 1)">Back</button>
                    <button type="submit" :disabled="saving || (isRenewal && !renewalDetails)" class="admin-primary-button">
                        {{ saving ? 'Saving...' : 'Submit transaction' }}
                    </button>
                </footer>
            </form>
        </dialog>
    </Teleport>
</template>
