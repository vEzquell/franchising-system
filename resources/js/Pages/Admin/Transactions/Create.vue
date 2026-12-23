<script setup>
    import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
    import { Loader2, X } from 'lucide-vue-next'
    import http from '@/lib/http'
    import FranchiseSelect from './FranchiseSelect.vue'
    import ReportFields from './ReportFields.vue'
    import Attachments from './Attachments.vue'
    import RenewalDetails from './RenewalDetails.vue'
    import FilingAmendment from './FilingAmendment.vue'
    import Field from './Field.vue'
    import DocumentPreview from '../Ownership/DocumentPreview.vue'
    import { orderPreviewAttachments } from './attachmentPreview'
    import { transactionTypes } from './transactionTypes'

    const open = defineModel('open', { type: Boolean, default: false })
    const props = defineProps({
        stickerFiling: Boolean,
        initialFranchise: { type: Object, default: null },
        attachmentLimits: { type: Object, required: true },
    })

    const generalTransactionTypes = transactionTypes.filter(type => type.value !== 'sticker')

    const defaultRemarks = {
        renewal: 'Extension of MTOP Validity',
        renewal_transfer: 'Extension of MTOP Validity & Transfer of Franchise',
        renewal_amendment: 'Extension of MTOP Validity & Amendment of Franchise',
        renewal_substitution: 'Extension of MTOP Validity & Substitution of Unit',
        transfer: 'Transfer of Franchise',
        substitution: 'Substitution of Unit',
        amendment: 'Amendment of Franchise',
        sticker: 'Sticker Application',
        renewal_subst_transfer: 'Extension of MTOP Validity, Substitution of Unit & Transfer of Franchise',
        renewal_subst_amendment: 'Extension of MTOP Validity, Amendment of Franchise & Substitution of Unit',
        transfer_substitution: 'Substitution of Unit & Transfer of Franchise',
        transfer_amendment: 'Amendment of Franchise & Transfer of Franchise',
        substitution_amendment: 'Amendment of Franchise & Substitution of Unit',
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
    const preview = ref(null)
    const previewPanel = ref(null)
    const previewVisible = ref(false)
    const requiredAttachments = ref([])
    const savedDocuments = ref({})
    const reusedDocuments = ref([])
    const canSaveDocuments = ref(false)
    const savingDocument = ref(false)
    const previewDocuments = computed(() => {
        const queuedKeys = new Set(files.value.map(item => item.requirementKey))
        const saved = requiredAttachments.value
            .filter(({ key }) => savedDocuments.value[key] && !queuedKeys.has(key))
            .map(({ key }) => ({ ...savedDocuments.value[key], document_key: key }))
        const queued = files.value.map(item => ({
            ...item, document_key: item.requirementKey, original_name: item.file.name, mime_type: item.file.type,
        }))

        return orderPreviewAttachments([...saved, ...queued])
    })
    const loadingDocuments = ref(false)
    const documentError = ref('')
    let documentsRequest
    const reportFields = ref({})
    const renewalDetails = ref(null)
    const renewalFields = ref({})
    const substitutionFields = ref({})
    const transferFields = ref({})
    const emptyAmendment = () => ({ owner_id: '', owner: {}, vehicle_id: '', vehicle: {} })
    const amendmentFields = ref(emptyAmendment())
    const newOwnerFields = [
        { key: 'first_name', label: 'First name', required: true },
        { key: 'middle_name', label: 'Middle name' },
        { key: 'last_name', label: 'Last name', required: true },
        { key: 'address', label: 'Address' },
        { key: 'contact_number', label: 'Contact number', type: 'tel' },
    ]
    const replacementFields = [
        { key: 'make_type', label: 'Make / model' },
        { key: 'motor_number', label: 'Engine number' },
        { key: 'chassis_number', label: 'Chassis number' },
        { key: 'plate_number', label: 'Plate number' },
        { key: 'mv_file_no', label: 'MV File No.', optional: true },
        { key: 'conveyance', label: 'Conveyance', optional: true },
    ]
    const loadingRenewal = ref(false)
    const renewalError = ref('')
    const includesRenewal = computed(() => selectedTypeValue.value === 'renewal' || selectedType.value?.types?.includes('renewal'))
    const includesSubstitution = computed(() => selectedTypeValue.value === 'substitution' || selectedType.value?.types?.includes('substitution'))
    const includesTransfer = computed(() => selectedTypeValue.value === 'transfer' || selectedType.value?.types?.includes('transfer'))
    const includesAmendment = computed(() => selectedTypeValue.value === 'amendment' || selectedType.value?.types?.includes('amendment'))
    const includesSticker = computed(() => selectedTypeValue.value === 'sticker')
    const needsFilingDetails = computed(() => includesSticker.value || includesRenewal.value || includesSubstitution.value || includesTransfer.value || includesAmendment.value)
    const detailsFranchiseId = computed(() => open.value && needsFilingDetails.value ? franchise.value?.id : null)
    const previousVehicleOptions = computed(() => (renewalDetails.value?.vehicles ?? []).map(vehicle => ({
        value: vehicle.id,
        label: [vehicle.make_type, vehicle.plate_number, vehicle.motor_number].filter(Boolean).join(' · ') || 'Vehicle with no identifying details',
    })))
    const linerLabel = liner => [liner.name, liner.route].filter(Boolean).join(' · ')
    const linerOptions = computed(() => [
        {
            value: 'current',
            label: renewalDetails.value?.current_liner ? `Keep ${linerLabel(renewalDetails.value.current_liner)}` : 'Keep without a liner',
        },
        ...(renewalDetails.value?.liners ?? []).map(liner => ({ value: liner.id, label: linerLabel(liner) })),
    ])
    let renewalRequest
    const errors = ref({})
    const errorMessage = ref('')
    const saving = ref(false)
    const stepLabels = ['Transaction type', 'Franchise']
    const typeError = computed(() => errors.value['filings.0.transaction_type'] ?? errors.value['filings.0'])

    async function loadDocuments() {
        documentsRequest?.abort()
        preview.value?.close()
        loadingDocuments.value = false
        documentError.value = ''
        requiredAttachments.value = []
        savedDocuments.value = {}
        reusedDocuments.value = []
        canSaveDocuments.value = false

        if (!open.value || !franchise.value?.id || !selectedTypeValue.value) return

        const request = new AbortController()
        documentsRequest = request
        loadingDocuments.value = true
        try {
            const { data } = await http.get(route('transactions.documents.index', franchise.value.id), {
                params: { type: selectedTypeValue.value },
                signal: request.signal,
                timeout: 30000,
            })
            if (request.signal.aborted) return
            if (!Array.isArray(data?.requirements) || !data.saved || typeof data.saved !== 'object') {
                documentError.value = 'The server returned an unreadable document list.'
                return
            }

            requiredAttachments.value = data.requirements
            savedDocuments.value = data.saved
            reusedDocuments.value = Object.keys(data.saved)
            canSaveDocuments.value = data.can_save
        } catch (error) {
            if (request.signal.aborted) return

            const status = error.response?.status
            if (status === 401 || status === 419) {
                documentError.value = 'Your session expired. Sign in again to load the documents.'
            } else if (status === 403) {
                documentError.value = 'Your account does not have permission to load these documents.'
            } else if (status === 404) {
                documentError.value = 'The saved-document list was not found for this franchise. Refresh the page and try again.'
            } else if (error.code === 'ECONNABORTED' || error.code === 'ETIMEDOUT') {
                documentError.value = 'Loading the documents timed out.'
            } else {
                documentError.value = status
                    ? `The server could not load the required documents and saved scans (HTTP ${status}).`
                    : 'Could not reach the server to load the required documents and saved scans.'
            }
        } finally {
            if (!request.signal.aborted) loadingDocuments.value = false
        }
    }

    async function revealPreview() {
        if (window.matchMedia('(min-width: 1024px)').matches) return

        await nextTick()
        previewPanel.value?.scrollIntoView({ block: 'start' })
    }

    function previewSaved(attachment) {
        preview.value?.show(franchise.value.id, [attachment], attachment)
        revealPreview()
    }

    function previewAll(reveal = false) {
        if (!preview.value || !open.value || !previewDocuments.value.length) return

        preview.value.show(franchise.value.id, previewDocuments.value)
        if (reveal) revealPreview()
    }

    watch([preview, savedDocuments], () => previewAll(), { flush: 'post' })

    async function saveRequiredDocument(requirement, file) {
        if (file.size > 5 * 1024 * 1024) {
            throw new Error('Each document must be no larger than 5 MB.')
        }

        savingDocument.value = true
        try {
            const payload = new FormData()
            payload.append('type', selectedTypeValue.value)
            payload.append('document_key', requirement.key)
            payload.append('file', file)
            const { data } = await http.post(route('transactions.documents.index', franchise.value.id), payload, { timeout: 60000 })
            if (!data?.document?.id || !data.document.preview_url) {
                throw new Error('The server did not confirm that the document was saved.')
            }

            savedDocuments.value = { ...savedDocuments.value, [requirement.key]: data.document }
            if (!reusedDocuments.value.includes(requirement.key)) reusedDocuments.value.push(requirement.key)
        } catch (error) {
            if (!error.isAxiosError) throw error

            const status = error.response?.status
            const messages = {
                401: 'Your session expired. Sign in again to save the document.',
                403: 'Your account does not have permission to save this document.',
                404: 'The document upload could not find this franchise (HTTP 404).',
                405: 'This server does not accept document uploads at this address (HTTP 405).',
                413: 'The scan exceeds the server’s upload limit (HTTP 413).',
                419: 'Your session expired. Sign in again to save the document.',
            }
            const validationMessage = status === 422 ? error.response.data?.message : null
            const timedOut = error.code === 'ECONNABORTED' || error.code === 'ETIMEDOUT'
            const fallback = status ? `The server could not save this document (HTTP ${status}).`
                : timedOut ? 'Saving the scan timed out. Click Done to try again.'
                    : 'Could not reach the server. Click Done to try again.'

            throw new Error(messages[status] || validationMessage || fallback)
        } finally {
            savingDocument.value = false
        }
    }

    function previewQueued(item) {
        preview.value?.showFile(item.file, item.document_name)
        revealPreview()
    }

    async function loadFilingDetails(preserveFields = false) {
        renewalRequest?.abort()
        const previousVehicles = renewalDetails.value?.vehicles
        const previousLiner = renewalDetails.value?.liners?.find(liner => liner.id === transferFields.value.liner_id)
        renewalDetails.value = null
        if (!preserveFields) renewalFields.value = { ttfo_number: '', plate_number: '', mv_file_no: '' }
        substitutionFields.value.previous_vehicle_id = ''
        errors.value = Object.fromEntries(Object.entries(errors.value).filter(([field]) => !field.startsWith('filings.0.renewal_details.') && field !== 'filings.0.substitution_details.previous_vehicle_id'))
        renewalError.value = ''
        loadingRenewal.value = false

        const franchiseId = detailsFranchiseId.value
        if (!franchiseId) return

        const request = new AbortController()
        renewalRequest = request
        loadingRenewal.value = true
        try {
            const { data } = await http.get(route('transactions.renewal-details', franchiseId), {
                params: {
                    include_transfer: includesTransfer.value ? 1 : undefined,
                    include_amendment: includesAmendment.value ? 1 : undefined,
                },
                signal: request.signal,
            })
            if (!request.signal.aborted) {
                if (preserveFields && (data.vehicles.length !== 1 || data.vehicles[0].edit_id !== previousVehicles?.[0]?.edit_id)) {
                    renewalFields.value.plate_number = ''
                    renewalFields.value.mv_file_no = ''
                }
                renewalDetails.value = data
                for (const [group, targets] of Object.entries({ owner: data.amendment_owners ?? [], vehicle: data.vehicles })) {
                    if (!targets.some(target => target.id === amendmentFields.value[`${group}_id`])) {
                        amendmentFields.value[`${group}_id`] = ''
                    }
                }
                if (includesTransfer.value) {
                    transferFields.value.liner_id = data.liners.find(liner =>
                        liner.name === previousLiner?.name && liner.route === previousLiner?.route)?.id ?? 'current'
                }
                substitutionFields.value.previous_vehicle_id = data.vehicles.length === 1 ? data.vehicles[0].id : ''
                franchise.value = { ...franchise.value, franchise_number: data.franchise.franchise_number }
            }
        } catch {
            if (!request.signal.aborted) renewalError.value = 'Unable to load the current franchise, owner, and vehicle details.'
        } finally {
            if (!request.signal.aborted) loadingRenewal.value = false
        }
    }

    function refreshEditedRenewalDetails(section) {
        if (section === 'franchise') renewalFields.value.ttfo_number = ''
        if (section === 'vehicle') {
            renewalFields.value.plate_number = ''
            renewalFields.value.mv_file_no = ''
        }
        loadFilingDetails(true)
    }

    watch([detailsFranchiseId, includesTransfer, includesAmendment], () => {
        substitutionFields.value = {}
        transferFields.value = {}
        amendmentFields.value = emptyAmendment()
        loadFilingDetails()
    })
    onBeforeUnmount(() => {
        renewalRequest?.abort()
        documentsRequest?.abort()
    })

    watch([open, () => franchise.value?.id, selectedTypeValue], () => {
        files.value = []
        loadDocuments()
    })

    watch(open, async value => {
        await nextTick()
        if (value) {
            step.value = props.stickerFiling ? 2 : 1
            franchise.value = props.initialFranchise
            selectedTypeValue.value = props.stickerFiling ? 'sticker' : ''
            files.value = []
            reportFields.value = {}
            errors.value = {}
            errorMessage.value = ''
            if (props.stickerFiling && franchise.value) {
                await goToStep(3)
                return
            }
            if (!dialog.value.open) dialog.value.showModal()
            await nextTick()
            stepPanel.value?.querySelector('select')?.focus()
        } else {
            dialog.value.close()
            typeDialog.value.close()
        }
    })

    function close() {
        if (!saving.value && !savingDocument.value) open.value = false
    }

    async function goToStep(destination) {
        const previous = step.value
        const openingTypeDialog = destination > stepLabels.length
        if (openingTypeDialog) {
            const typeValue = selectedType.value?.value
            if (!typeValue) return
            reportFields.value[typeValue] ??= { remarks: defaultRemarks[typeValue] ?? '' }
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
        if (saving.value || savingDocument.value || !selectedType.value) return
        if (step.value === 1 || (step.value === 2 && franchise.value)) {
            await goToStep(step.value + 1)
            return
        }
        if (!franchise.value || (needsFilingDetails.value && !renewalDetails.value)) return
        errors.value = {}
        errorMessage.value = ''
        const payload = new FormData()
        payload.append('franchise_id', franchise.value.id)
        const prefix = 'filings[0]'
        payload.append(`${prefix}[transaction_type]`, selectedType.value.value)
        Object.entries(reportFields.value[selectedType.value.value]).forEach(([field, value]) => {
            payload.append(`${prefix}[${field}]`, value)
        })
        if (includesRenewal.value) {
            const { ttfo_number, plate_number, mv_file_no } = renewalFields.value
            const currentVehicle = renewalDetails.value.can_update_vehicle && renewalDetails.value.vehicles.length === 1 ? renewalDetails.value.vehicles[0] : null
            const fields = {
                ttfo_number: renewalDetails.value.can_edit_franchise && !renewalDetails.value.franchise.ttfo_number?.trim() ? ttfo_number.trim() : '',
                plate_number: currentVehicle && !currentVehicle.plate_number?.trim() ? plate_number.trim() : '',
                mv_file_no: currentVehicle && !currentVehicle.mv_file_no?.trim() ? mv_file_no.trim() : '',
            }

            for (const [field, value] of Object.entries(fields)) {
                if (value) payload.append(`${prefix}[renewal_details][${field}]`, value)
            }
            if (fields.plate_number || fields.mv_file_no) {
                payload.append(`${prefix}[renewal_details][vehicle_id]`, currentVehicle.id)
            }
        }
        if (includesSubstitution.value) {
            for (const [field, value] of Object.entries(substitutionFields.value)) {
                if (value?.trim()) payload.append(`${prefix}[substitution_details][${field}]`, value.trim())
            }
        }
        if (includesTransfer.value) {
            for (const [field, value] of Object.entries(transferFields.value)) {
                if (field === 'liner_id' && value === 'current') continue
                if (value?.trim()) payload.append(`${prefix}[transfer_details][${field}]`, value.trim())
            }
        }
        if (includesAmendment.value) {
            let hasAmendment = false
            for (const group of ['owner', 'vehicle']) {
                const target = amendmentFields.value[`${group}_id`]
                const changes = Object.entries(amendmentFields.value[group]).filter(([, value]) => value?.trim())
                if (!changes.length) continue
                if (!target) {
                    errors.value = { [`filings.0.amendment_details.${group}_id`]: `Select a current ${group} to amend.` }
                    return
                }

                hasAmendment = true
                payload.append(`${prefix}[amendment_details][${group}_id]`, target)
                for (const [field, value] of changes) {
                    payload.append(`${prefix}[amendment_details][${group}][${field}]`, value.trim())
                }
            }
            if (!hasAmendment) {
                errors.value = { 'filings.0.amendment_details': 'Enter at least one proposed owner or vehicle change.' }
                return
            }
        }
        if (loadingDocuments.value || documentError.value) return
        const replaced = new Set(files.value.map(item => item.requirementKey))
        reusedDocuments.value.filter(key => !replaced.has(key)).forEach((key, index) => {
            payload.append(`${prefix}[reused_attachments][${index}]`, savedDocuments.value[key].id)
        })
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
                        <p v-if="!stickerFiling" class="text-xs text-gray-500">Step {{ step }} of {{ stepLabels.length }}</p>
                        <h2 id="transaction-flow-title" class="text-lg font-bold text-brand-900"> {{ stickerFiling ? 'New Sticker Transaction' : 'Add Transaction' }} </h2>
                    </div>
                    <button type="button" :disabled="saving" aria-label="Close transaction" class="rounded-lg p-2 hover:bg-brand-50 disabled:opacity-50" @click="close"><X class="h-5 w-5" /></button>
                </div>

                <p v-if="errorMessage" role="alert" class="text-sm text-red-600">{{ errorMessage }}</p>
                <fieldset ref="stepPanel" tabindex="-1" :disabled="saving" class="space-y-3">
                    <legend class="mb-2 text-sm font-semibold text-gray-800">{{ stepLabels[step - 1] }}</legend>
                    <template v-if="step === 1">
                        <select
                            v-model="selectedTypeValue"
                            aria-label="Transaction type"
                            class="w-full rounded-xl border border-brand-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-800 focus:border-brand-600 focus:outline-2 focus:outline-brand-200 disabled:opacity-60"
                        >
                            <option value="" disabled>Select a transaction type</option>
                            <option v-for="type in generalTransactionTypes" :key="type.value" :value="type.value">{{ type.label }}</option>
                        </select>
                        <p v-if="typeError" role="alert" class="text-sm text-red-600">{{ typeError }}</p>
                    </template>
                    <FranchiseSelect v-else-if="step === 2 && open" v-model="franchise" :error="errors.franchise_id" />
                </fieldset>
                <div class="flex justify-end gap-3 border-t border-brand-50 pt-4">
                    <button type="button" class="admin-page-button" @click="close">Cancel</button>
                    <button v-if="step === 2 && !stickerFiling" type="button" class="admin-page-button" @click="goToStep(1)">Back</button>
                    <button type="submit" :disabled="!selectedType || (step === 2 && !franchise)" class="admin-primary-button">Next</button>
                </div>
            </form>
        </dialog>
        <dialog ref="typeDialog" aria-labelledby="type-filing-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-xl overflow-y-auto p-0 lg:h-[calc(100dvh-2rem)] lg:max-w-7xl lg:overflow-hidden" @cancel.prevent="close">
            <form v-if="step === 3 && selectedType" class="lg:flex lg:h-full lg:flex-col" @submit.prevent="submit">
                <header class="admin-panel-header flex shrink-0 items-center justify-between gap-3">
                    <div>
                        <h2 id="type-filing-title" class="text-lg font-bold text-brand-900">{{ selectedType.label }} filing</h2>
                        <p class="mt-1 text-sm text-slate-600">{{ franchise?.franchise_number }}</p>
                    </div>
                    <button type="button" :disabled="saving || savingDocument" aria-label="Close filing" class="rounded-xl p-2 text-slate-500 hover:bg-brand-50" @click="close"><X aria-hidden="true" class="h-5 w-5" /></button>
                </header>
                <div class="grid gap-5 px-5 py-4 sm:px-6 lg:min-h-0 lg:flex-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)] lg:grid-rows-[minmax(0,1fr)]">
                <div class="min-h-0 min-w-0 lg:overflow-y-auto lg:overscroll-y-contain lg:pr-2 lg:[scrollbar-gutter:stable]">
                    <fieldset ref="typePanel" tabindex="-1" :disabled="saving" class="min-w-0 space-y-4">
                        <p v-if="errorMessage" role="alert" class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ errorMessage }}</p>
                        <template v-if="needsFilingDetails">
                            <p v-if="loadingRenewal" role="status" class="text-sm text-slate-600">Loading franchise, owner, and vehicle details...</p>
                            <p v-else-if="renewalError" role="alert" class="text-sm text-red-700">{{ renewalError }}</p>
                            <RenewalDetails
                                v-else-if="(includesRenewal || includesSticker) && renewalDetails"
                                v-model="renewalFields"
                                :read-only="includesSticker"
                                :details="renewalDetails"
                                :errors="activeFieldErrors"
                                :franchise-reference="franchise.id"
                                :disabled="saving"
                                @saved="refreshEditedRenewalDetails"
                            />
                            <button v-if="renewalError || activeFieldErrors['substitution_details.previous_vehicle_id'] || activeFieldErrors['transfer_details.liner_id'] || Object.keys(activeFieldErrors).some(field => field.startsWith('renewal_details.'))" type="button" class="text-sm font-semibold text-brand-900 underline" @click="loadFilingDetails()">Refresh franchise details</button>
                        </template>
                        <FilingAmendment
                            v-if="includesAmendment && renewalDetails"
                            v-model="amendmentFields"
                            :details="renewalDetails"
                            :errors="activeFieldErrors"
                        />
                        <fieldset v-if="includesTransfer && renewalDetails" class="space-y-3 rounded-xl border border-brand-100 p-4">
                            <legend class="px-1 text-sm font-semibold text-slate-800">New owner and operation</legend>
                            <p v-if="activeFieldErrors.transfer_details" role="alert" class="text-sm text-red-600">{{ activeFieldErrors.transfer_details }}</p>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <Field v-for="field in newOwnerFields" :key="field.key" v-model="transferFields[field.key]" :name="`transfer_details.${field.key}`" :label="field.label" :type="field.type" :errors="activeFieldErrors" :required="field.required" />
                                <Field v-model="transferFields.conveyance" name="transfer_details.conveyance" label="Mode of conveyance" :errors="activeFieldErrors" />
                            </div>
                            <Field v-model="transferFields.liner_id" name="transfer_details.liner_id" label="Liner and route of operation" :options="linerOptions" :errors="activeFieldErrors" />
                        </fieldset>
                        <fieldset v-if="includesSubstitution && renewalDetails" class="space-y-3 rounded-xl border border-brand-100 p-4">
                            <legend class="px-1 text-sm font-semibold text-slate-800">Replacement unit</legend>
                            <Field v-if="previousVehicleOptions.length" v-model="substitutionFields.previous_vehicle_id" name="substitution_details.previous_vehicle_id" label="Unit to replace" :options="previousVehicleOptions" :errors="activeFieldErrors" required />
                            <p v-else class="text-sm text-slate-600">No current unit is recorded for this franchise.</p>
                            <p v-if="activeFieldErrors.substitution_details" role="alert" class="text-sm text-red-600">{{ activeFieldErrors.substitution_details }}</p>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <Field v-for="field in replacementFields" :key="field.key" v-model="substitutionFields[field.key]" :name="`substitution_details.${field.key}`" :label="field.label" :errors="activeFieldErrors" :required="!field.optional" />
                            </div>
                        </fieldset>
                        <ReportFields v-model="reportFields[selectedType.value]" prefix="filing-report" :errors="activeFieldErrors" />
                        <p v-if="loadingDocuments" role="status" class="flex items-center gap-2 rounded-lg border border-brand-100 bg-brand-50 p-3 text-sm text-brand-900">
                            <Loader2 aria-hidden="true" class="size-4 shrink-0 motion-safe:animate-spin" /> Loading required documents and saved scans…
                        </p>
                        <p v-else-if="documentError" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-700">
                            {{ documentError }} <button type="button" class="font-semibold underline" @click="loadDocuments">Retry</button>
                        </p>
                        <p v-if="activeFieldErrors.reused_attachments" role="alert" class="text-sm text-red-700">
                            {{ activeFieldErrors.reused_attachments }} <button type="button" class="font-semibold underline" @click="loadDocuments">Refresh saved scans</button>
                        </p>
                        <Attachments
                            v-if="!loadingDocuments && !documentError"
                            v-model="files"
                            v-model:reused="reusedDocuments"
                            filing
                            :saved="savedDocuments"
                            :requirements="requiredAttachments"
                            :errors="activeFieldErrors"
                            :max-name-length="191"
                            :max-files="attachmentLimits.files"
                            :max-total-megabytes="attachmentLimits.totalMegabytes"
                            :save-required-document="canSaveDocuments ? saveRequiredDocument : undefined"
                            :saving-document="savingDocument"
                            :can-preview-all="previewDocuments.length > 0"
                            @preview="previewSaved"
                            @preview-all="previewAll(true)"
                            @preview-file="previewQueued"
                            @removed="preview?.close()"
                        />
                    </fieldset>
                </div>
                <aside ref="previewPanel" aria-label="Attachment preview" class="flex min-h-0 min-w-0 flex-col" :class="previewVisible && 'h-[calc(100dvh-4rem)] lg:h-auto'">
                    <DocumentPreview ref="preview" inline expandable fill-height combined-title="All attachments" combined-filename="franchise-attachments.pdf" @visibility-change="previewVisible = $event" />
                    <div v-if="!previewVisible" :aria-busy="loadingDocuments" class="rounded-xl border border-dashed border-brand-200 bg-slate-50 p-6 text-sm text-slate-600">
                        <span v-if="loadingDocuments">The preview will open when the saved scans have loaded.</span>
                        <span v-else-if="documentError">Preview unavailable. Retry loading the document list.</span>
                        <span v-else>Select a saved or newly scanned document to preview it here.</span>
                    </div>
                </aside>
                </div>
                <footer class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-brand-100 bg-slate-50 px-5 py-4 sm:px-6">
                    <button type="button" :disabled="saving || savingDocument" class="admin-page-button" @click="goToStep(step - 1)">Back</button>
                    <button type="submit" :disabled="saving || savingDocument || loadingDocuments || Boolean(documentError) || (needsFilingDetails && !renewalDetails)" class="admin-primary-button">
                        {{ saving ? 'Saving...' : 'Submit transaction' }}
                    </button>
                </footer>
            </form>
        </dialog>
    </Teleport>
</template>
