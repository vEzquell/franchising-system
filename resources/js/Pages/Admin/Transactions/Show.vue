<script setup>
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { Pencil, X } from 'lucide-vue-next'
import http from '@/lib/http'
import { formatOwnerName } from '@/lib/formatOwnerName'
import ReportFields from './ReportFields.vue'
import Field from './Field.vue'
import { amendmentFieldLabel, amendmentVehicleLabel } from './amendmentFields'
import TransactionAttachments from './TransactionAttachments.vue'
import EditFranchiseSection from '../Franchise/EditFranchiseSection.vue'
const open = defineModel('open', { type: Boolean, default: false })
const props = defineProps({ transactionId: String })
const emit = defineEmits(['status-updated', 'report-fields-updated'])
const route = inject('route')
const dialog = ref(null)
const transaction = ref(null)
const loading = ref(false)
const errorMessage = ref('')
const nextStatuses = ref([])
const canApprove = ref(false)
const approvalDialog = ref(null)
const approvalDetails = ref({})
const certificateApprovalDefaults = ref({})
const approvalErrors = ref({})
const approvalError = ref('')
const releasesSticker = ref(false)
const documentRequirements = ref([])
const selectedStatus = ref('')
const saving = ref(false)
const statusError = ref('')
const reviewRestriction = ref('')
const canEditReportFields = ref(false)
const editingReport = ref(false)
const reportFields = ref({})
const reportErrors = ref({})
const reportError = ref('')
const correction = ref(null)
const canResubmit = ref(false)
const reason = ref('')
const flagged = ref([])
const replacements = ref({})
const additions = ref([])
const additionLimits = ref(null)
const additionErrors = ref({})
const correctionRemarks = ref('')
const correctionRemarksInput = ref(null)
const correctionError = ref('')
const correctionEditors = ref(null)
const sectionEditor = ref(null)
const draftDialog = ref(null)
const draftKind = ref('transfer')
const draft = ref({})
const correctionEdits = ref({})
const correctionFieldErrors = ref({})
const openFlags = computed(() => correction.value?.open ? correction.value.flagged_attachments : [])
const readyToResubmit = computed(() => openFlags.value.every(id => replacements.value[id])
    && additions.value.every(({ document_name }) => document_name.trim()))
const statusLabels = { under_review: 'Under review', rejected: 'Return for correction', cancelled: 'Cancel' }
const approvalFields = [
    { key: 'ttfo_number', label: 'New TTFO number' },
    { key: 'date_issued', label: 'Issued date', type: 'date' },
    { key: 'expiration_date', label: 'New expiration date', type: 'date' },
    { key: 'sp_resolution_number', label: 'SP Resolution No.' },
    { key: 'sp_resolution_approved_date', label: 'Date approved per SP resolution', type: 'date' },
    { key: 'entered_and_controlled_date', label: 'Date entered and controlled', type: 'date' },
]
const vehicleFields = [
    { key: 'make_type', label: 'Make / type' },
    { key: 'plate_number', label: 'Plate number' },
    { key: 'mv_file_no', label: 'MV File No.' },
    { key: 'motor_number', label: 'Motor/Engine number' },
    { key: 'chassis_number', label: 'Chassis number' },
]
const substitutionVehicleFields = [
    { key: 'make_type', label: 'Make / model' },
    { key: 'motor_number', label: 'Engine number' },
    { key: 'chassis_number', label: 'Chassis number' },
    { key: 'plate_number', label: 'Plate number' },
    { key: 'mv_file_no', label: 'MV File No.' },
]
const conveyanceField = { key: 'conveyance', label: 'Mode of conveyance' }
const draftSections = {
    transfer: {
        title: 'Edit ownership transfer',
        fields: [
            { key: 'first_name', label: 'First name', required: true },
            { key: 'middle_name', label: 'Middle name' },
            { key: 'last_name', label: 'Last name', required: true },
            { key: 'address', label: 'Address' },
            { key: 'contact_number', label: 'Contact number', type: 'tel' },
            conveyanceField,
            { key: 'liner_id', label: 'Liner and route of operation', required: true },
        ],
    },
    substitution: {
        title: 'Edit replacement unit',
        fields: [...substitutionVehicleFields.map(field => ({ ...field, required: field.key !== 'mv_file_no' })), conveyanceField],
    },
    vehicle: { title: 'Edit requested vehicle', fields: vehicleFields },
    renewal: {
        title: 'Edit requested renewal dates',
        fields: [
            { key: 'renewal_date', label: 'Requested renewal date', type: 'date', required: true },
            { key: 'new_expiration_date', label: 'Requested expiration date', type: 'date', required: true },
        ],
    },
    certificate_issue_date: {
        title: 'Edit requested certificate issue date',
        fields: [{ key: 'certificate_issue_date', label: 'Requested certificate issue date', type: 'date', required: true }],
    },
}
const editButtonClass = 'inline-flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold text-brand-900 hover:bg-brand-50 focus-visible:outline-2 focus-visible:outline-brand-600 disabled:opacity-50'
const draftEditor = computed(() => draftSections[draftKind.value])
const linerOptions = computed(() => [
    { value: 'current', label: 'Keep the current liner' },
    ...(correctionEditors.value?.liners ?? []).map(liner => ({
        value: liner.id,
        label: [liner.name, liner.route].filter(Boolean).join(' · '),
    })),
])
const displayedTransfer = computed(() => {
    const transfer = transaction.value?.transfer_details
    const edits = correctionEdits.value.transfer
    if (!transfer || !edits) return transfer

    const { liner_id, conveyance, ...owner } = edits
    const liner = liner_id === 'current'
        ? correctionEditors.value.current_liner
        : correctionEditors.value.liners.find(option => option.id === liner_id)
    return { ...transfer, liner, conveyance, new_owner: { ...transfer.new_owner, ...owner } }
})
const vehicle = computed(() => {
    const details = transaction.value?.vehicle_details

    return details ? { ...details.vehicle, ...details.vehicle_details, ...correctionEdits.value.vehicle } : transaction.value?.filing_vehicle
})
const substitutionVehicles = computed(() => {
    const filing = transaction.value?.substitution_details
    const substitution = transaction.value?.substitution
    if (!filing && !substitution) return []

    const replacement = filing
        ? { ...filing.new_vehicle, ...correctionEdits.value.substitution }
        : (transaction.value.vehicle_details ? vehicle.value : substitution?.new_vehicle)
    return [
        { label: 'Previous unit', details: filing ? filing.previous_vehicle : substitution.previous_vehicle, fields: substitutionVehicleFields },
        {
            label: 'Replacement unit',
            details: replacement,
            fields: filing
                ? [...substitutionVehicleFields, conveyanceField]
                : substitutionVehicleFields,
        },
    ]
})
const approvalLabel = () => transaction.value?.first_approved_at ? 'Record second approval' : 'Record first approval'

const transactionStatus = computed(() => {
    if (correction.value?.open) return 'Needs correction'
    return transaction.value?.status.replaceAll('_', ' ')
})
let request
async function load() {
    request?.abort()
    const current = new AbortController()
    request = current
    loading.value = true
    errorMessage.value = ''
    nextStatuses.value = []
    canApprove.value = false
    selectedStatus.value = ''
    reason.value = ''
    flagged.value = []
    replacements.value = {}
    additions.value = []
    additionErrors.value = {}
    correctionError.value = ''
    correctionEdits.value = {}
    correctionFieldErrors.value = {}
    try {
        const { data } = await http.get(route('transactions.show', props.transactionId), { signal: current.signal })
        if (!current.signal.aborted) {
            transaction.value = data.transaction
            nextStatuses.value = data.next_statuses
            canApprove.value = data.can_approve
            certificateApprovalDefaults.value = data.certificate_approval_defaults
            releasesSticker.value = data.releases_sticker
            documentRequirements.value = data.document_requirements
            reviewRestriction.value = data.review_restriction
            canEditReportFields.value = data.can_edit_report_fields
            correction.value = data.correction
            canResubmit.value = data.can_resubmit_correction
            additionLimits.value = data.correction_attachment_limits
            correctionEditors.value = data.correction_editors
            correctionRemarks.value = data.transaction.remarks ?? ''
        }
    } catch (error) { if (!current.signal.aborted) errorMessage.value = 'Unable to load transaction.' }
    finally { if (request === current) loading.value = false }
}

function editFranchiseRecord(section, record) {
    sectionEditor.value.show(section, record, transaction.value.franchise.id)
}

function franchiseRecordSaved(section, id, record) {
    if (section === 'franchise') {
        Object.assign(transaction.value.franchise, record)
        correctionEditors.value.franchise_status = record.recorded_status
    } else if (section === 'owner') {
        const owner = transaction.value.current_owners.find(owner => owner.edit_id === id)
        Object.assign(owner, record.owner, { id: owner.id, started_at: record.started_at })
    } else {
        Object.assign(transaction.value.filing_vehicle, record)
    }
    emit('status-updated', 'Franchise record updated.')
}

function openCorrectionDraft(section) {
    draftKind.value = section
    const sources = {
        transfer: {
            ...transaction.value.transfer_details?.new_owner,
            conveyance: transaction.value.transfer_details?.conveyance,
            liner_id: correctionEditors.value?.transfer_liner_id ?? 'current',
        },
        substitution: transaction.value.substitution_details?.new_vehicle,
        vehicle: vehicle.value,
        renewal: transaction.value.renewal,
        certificate_issue_date: { certificate_issue_date: transaction.value.certificate_issue_date },
    }
    const values = correctionEdits.value[section] ?? sources[section]
    draft.value = Object.fromEntries(draftEditor.value.fields.map(({ key, type }) => {
        const value = values?.[key] ?? ''
        return [key, type === 'date' ? value.slice(0, 10) : value]
    }))
    draftDialog.value.showModal()
}

function saveCorrectionDraft() {
    correctionEdits.value[draftKind.value] = { ...draft.value }
    draftDialog.value.close()
}
function editReportFields() {
    reportFields.value = { remarks: transaction.value.remarks ?? '' }
    reportErrors.value = {}
    reportError.value = ''
    editingReport.value = true
}

async function saveReportFields() {
    if (saving.value) return
    saving.value = true
    reportErrors.value = {}
    reportError.value = ''
    try {
        const { data } = await http.patch(route('transactions.report-fields.update', props.transactionId), reportFields.value)
        Object.assign(transaction.value, data.fields)
        editingReport.value = false
        emit('report-fields-updated')
    } catch (error) {
        if (error.response?.status === 422) {
            reportErrors.value = Object.fromEntries(Object.entries(error.response.data.errors ?? {}).map(([field, messages]) => [field, messages[0]]))
        } else {
            reportError.value = 'Unable to save the report fields.'
        }
    } finally {
        saving.value = false
    }
}
async function updateStatus() {
    if (saving.value || !selectedStatus.value) return
    saving.value = true
    statusError.value = ''
    try {
        const payload = { status: selectedStatus.value }
        if (payload.status === 'rejected') {
            payload.reason = reason.value.trim()
            payload.flagged_attachments = flagged.value
        }
        const { data } = await http.patch(route('transactions.status.update', props.transactionId), payload)
        emit('status-updated', data.message)
        await load()
    } catch (error) {
        statusError.value = validationMessage(error, 'Unable to update the transaction status.')
    } finally {
        saving.value = false
    }
}
function validationMessage(error, fallback) {
    return Object.values(error.response?.data?.errors ?? {})[0]?.[0] ?? error.response?.data?.message ?? fallback
}
function openApproval() {
    approvalDetails.value = {
        date_issued: transaction.value.certificate_issue_date ?? transaction.value.renewal?.renewal_date?.slice(0, 10) ?? '',
        expiration_date: transaction.value.renewal?.new_expiration_date?.slice(0, 10) ?? '',
        ...certificateApprovalDefaults.value,
    }
    approvalErrors.value = {}
    approvalError.value = ''
    approvalDialog.value.showModal()
}

async function approve() {
    if (saving.value || !canApprove.value) return
    saving.value = true
    approvalErrors.value = {}
    approvalError.value = ''
    try {
        const { data } = await http.patch(route('transactions.approve', props.transactionId), approvalDetails.value)
        approvalDialog.value.close()
        emit('status-updated', data.message)
        await load()
    } catch (error) {
        approvalErrors.value = Object.fromEntries(Object.entries(error.response?.data?.errors ?? {}).map(([field, messages]) => [field, messages[0]]))
        approvalError.value = approvalFields.some(field => approvalErrors.value[field.key])
            ? 'Check the highlighted fields.'
            : validationMessage(error, 'Unable to approve the transaction.')
    } finally {
        saving.value = false
    }
}

async function resubmit() {
    if (saving.value || !canResubmit.value || !readyToResubmit.value) return
    saving.value = true
    correctionError.value = ''
    additionErrors.value = {}
    correctionFieldErrors.value = {}
    const payload = new FormData()
    payload.append('correction_id', correction.value.id)
    payload.append('remarks', correctionRemarks.value)
    for (const [section, fields] of Object.entries(correctionEdits.value)) {
        if (section === 'certificate_issue_date') {
            payload.append('details[certificate_issue_date]', fields.certificate_issue_date)
            continue
        }
        for (const [key, value] of Object.entries(fields)) {
            payload.append(`details[${section}][${key}]`, key === 'liner_id' && value === 'current' ? '' : value)
        }
    }
    openFlags.value.forEach((id, index) => {
        payload.append(`attachments[${index}][id]`, id)
        payload.append(`attachments[${index}][file]`, replacements.value[id])
    })
    additions.value.forEach(({ document_name, file }, index) => {
        payload.append(`new_attachments[${index}][document_name]`, document_name.trim())
        payload.append(`new_attachments[${index}][file]`, file)
    })
    try {
        const { data } = await http.post(route('transactions.corrections.resubmit', props.transactionId), payload)
        emit('status-updated', data.message)
        await load()
    } catch (error) {
        correctionError.value = validationMessage(error, 'Unable to resubmit the transaction.')
        correctionFieldErrors.value = Object.fromEntries(Object.entries(error.response?.data?.errors ?? {}).map(([field, messages]) => [field, messages[0]]))
        additionErrors.value = Object.fromEntries(Object.entries(correctionFieldErrors.value)
            .filter(([field]) => field === 'new_attachments' || field.startsWith('new_attachments.'))
            .map(([field, message]) => [field.replace('new_attachments', 'attachments'), message]))
    } finally {
        saving.value = false
    }
}
watch(selectedStatus, () => { statusError.value = '' })
watch(open, async value => {
    await nextTick()
    if (value) { transaction.value = null; statusError.value = ''; editingReport.value = false; dialog.value.showModal(); load() }
    else { request?.abort(); approvalDialog.value.close(); draftDialog.value.close(); dialog.value.close() }
})
onBeforeUnmount(() => request?.abort())
</script>
<template>
    <Teleport to="body">
        <dialog ref="dialog" aria-labelledby="transaction-details-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-7xl overflow-y-auto p-0" :class="transaction?.attachments.length ? 'md:open:flex md:h-[calc(100dvh-2rem)] md:max-w-[100rem] md:flex-col md:overflow-hidden' : ''" @cancel.prevent="!saving && (open = false)" @close="open = false">
            <div class="sticky top-0 z-10 flex shrink-0 items-center justify-between gap-3 border-b border-brand-100 bg-white px-5 py-3 sm:px-6"><h2 id="transaction-details-title" class="text-lg font-bold text-brand-900">{{ transaction?.transaction_type_name ? `${transaction.transaction_type_name} details` : 'Transaction details' }}</h2><button type="button" :disabled="saving" aria-label="Close transaction details" class="rounded-lg p-2 hover:bg-brand-50" @click="open = false"><X aria-hidden="true" class="h-5 w-5" /></button></div>
            <p v-if="loading" role="status" class="px-5 py-3 text-sm text-slate-600">Loading...</p><p v-if="errorMessage" role="alert" class="px-5 py-3 text-sm text-red-600">{{ errorMessage }} <button type="button" class="underline" @click="load">Retry</button></p>
            <TransactionAttachments v-if="open && transaction" :key="`${transactionId}:${correction?.open ?? false}`"
                v-model:flagged="flagged" v-model:replacements="replacements" v-model:additions="additions" :transaction-id="transactionId" :attachments="transaction.attachments"
                :requirements="documentRequirements" :addition-limits="additionLimits" :addition-errors="additionErrors"
                :selecting-corrections="selectedStatus === 'rejected'" :flagged-attachments="openFlags" :can-resubmit="canResubmit" :saving="saving">
                    <section class="space-y-2 rounded-xl border border-brand-100 p-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-semibold text-slate-800">Franchise details</h3>
                            <button v-if="correctionEditors?.franchise_status" type="button" :class="editButtonClass" :disabled="saving" aria-label="Edit franchise details"
                                @click="editFranchiseRecord('franchise', { ...transaction.franchise, status: correctionEditors.franchise_status })">
                                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                            </button>
                        </div>
                        <dl class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2">
                            <dt class="font-semibold text-slate-600">Franchise No.</dt><dd class="break-words">{{ transaction.franchise?.franchise_number ?? 'Not assigned' }}</dd>
                            <dt class="font-semibold text-slate-600">TTFO No.</dt><dd class="break-words">{{ transaction.franchise?.ttfo_number || 'Not recorded' }}</dd>
                            <dt class="font-semibold text-slate-600">Type</dt><dd class="break-words">{{ transaction.transaction_type_name ?? 'Unknown type' }}</dd>
                            <dt class="font-semibold text-slate-600">Status</dt><dd class="capitalize">{{ transactionStatus }}</dd>
                            <dt class="font-semibold text-slate-600">Created by</dt><dd class="break-words">{{ transaction.creator?.name ?? 'Unknown' }}</dd>
                            <dt class="font-semibold text-slate-600">Processed by</dt><dd class="break-words">{{ transaction.processor?.name ?? '—' }}</dd>
                            <template v-if="transaction.first_approved_at">
                                <dt class="font-semibold text-slate-600">First approval</dt><dd class="break-words">{{ transaction.first_approver?.name ?? 'Unknown' }}</dd>
                            </template>
                            <template v-if="transaction.second_approved_at">
                                <dt class="font-semibold text-slate-600">Second approval</dt><dd class="break-words">{{ transaction.second_approver?.name ?? 'Unknown' }}</dd>
                            </template>
                            <template v-if="transaction.endorsed_at">
                                <dt class="font-semibold text-slate-600">Endorsed by</dt><dd class="break-words">{{ transaction.endorser?.name ?? 'Unknown' }}</dd>
                            </template>
                            <dt class="font-semibold text-slate-600">Approved by</dt><dd class="break-words">{{ transaction.approver?.name ?? (transaction.status === 'approved' ? 'Unknown' : '—') }}</dd>
                        </dl>
                    </section>
                    <section class="space-y-2 rounded-xl border border-brand-100 p-4">
                        <h3 class="font-semibold text-slate-800">{{ transaction.current_owners.length > 1 ? 'Current owners' : 'Current owner' }}</h3>
                        <div v-if="transaction.current_owners.length" class="divide-y divide-brand-100">
                            <div v-for="owner in transaction.current_owners" :key="owner.id" class="py-2 first:pt-0 last:pb-0">
                                <button v-if="owner.edit_id" type="button" :class="[editButtonClass, 'float-right']" :disabled="saving" :aria-label="`Edit owner ${formatOwnerName(owner)}`"
                                    @click="editFranchiseRecord('owner', { id: owner.edit_id, owner, started_at: owner.started_at })">
                                    <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                                </button>
                                <dl class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2">
                                    <dt class="font-semibold text-slate-600">Name</dt>
                                    <dd class="break-words">{{ formatOwnerName(owner) || 'Unknown owner' }}</dd>
                                    <template v-if="'address' in owner">
                                        <dt class="font-semibold text-slate-600">Address</dt>
                                        <dd class="break-words">{{ owner.address || 'Not recorded' }}</dd>
                                    </template>
                                    <template v-if="'contact_number' in owner">
                                        <dt class="font-semibold text-slate-600">Contact number</dt>
                                        <dd class="break-words">{{ owner.contact_number || 'Not recorded' }}</dd>
                                    </template>
                                </dl>
                            </div>
                        </div>
                        <p v-else class="text-slate-600">No current owner recorded.</p>
                    </section>
                    <section v-if="displayedTransfer" class="space-y-2 rounded-xl border border-brand-100 p-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-semibold text-slate-800">Ownership transfer</h3>
                            <button v-if="canResubmit" type="button" :class="editButtonClass" :disabled="saving" aria-label="Edit ownership transfer" @click="openCorrectionDraft('transfer')">
                                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                            </button>
                        </div>
                        <dl class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2">
                            <dt class="font-semibold text-slate-600">New owner</dt>
                            <dd class="break-words">{{ formatOwnerName(displayedTransfer.new_owner) }}</dd>
                            <template v-if="displayedTransfer.new_owner.address">
                                <dt class="font-semibold text-slate-600">Address</dt>
                                <dd class="break-words">{{ displayedTransfer.new_owner.address }}</dd>
                            </template>
                            <template v-if="displayedTransfer.new_owner.contact_number">
                                <dt class="font-semibold text-slate-600">Contact number</dt>
                                <dd class="break-words">{{ displayedTransfer.new_owner.contact_number }}</dd>
                            </template>
                            <template v-if="displayedTransfer.liner">
                                <dt class="font-semibold text-slate-600">Liner</dt>
                                <dd class="break-words">{{ displayedTransfer.liner.name }}</dd>
                                <dt class="font-semibold text-slate-600">Route of operation</dt>
                                <dd class="break-words">{{ displayedTransfer.liner.route }}</dd>
                            </template>
                            <template v-if="displayedTransfer.conveyance">
                                <dt class="font-semibold text-slate-600">Mode of conveyance</dt>
                                <dd class="break-words">{{ displayedTransfer.conveyance }}</dd>
                            </template>
                        </dl>
                    </section>
                    <section v-if="substitutionVehicles.length" class="space-y-3 rounded-xl border border-brand-100 p-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-semibold text-slate-800">Vehicle substitution</h3>
                            <button v-if="canResubmit && transaction.substitution_details" type="button" :class="editButtonClass" :disabled="saving"
                                aria-label="Edit replacement unit" @click="openCorrectionDraft('substitution')">
                                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                            </button>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div v-for="unit in substitutionVehicles" :key="unit.label" class="space-y-2 rounded-lg bg-slate-50 p-3">
                                <h4 class="font-semibold text-slate-800">{{ unit.label }}</h4>
                                <dl v-if="unit.details" class="space-y-2">
                                    <div v-for="field in unit.fields" :key="field.key">
                                        <dt class="text-xs font-medium text-slate-600">{{ field.label }}</dt>
                                        <dd class="break-words">{{ unit.details[field.key] || 'Not recorded' }}</dd>
                                    </div>
                                </dl>
                                <p v-else class="text-slate-600">No unit recorded.</p>
                            </div>
                        </div>
                        <p v-if="transaction.substitution?.reason" class="whitespace-pre-line break-words">{{ transaction.substitution.reason }}</p>
                    </section>
                    <section v-else class="space-y-2 rounded-xl border border-brand-100 p-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-semibold text-slate-800">{{ transaction.vehicle_details ? 'Requested vehicle details' : 'Vehicle at filing' }}</h3>
                            <button v-if="canResubmit && (transaction.vehicle_details || correctionEditors?.vehicle_id)" type="button" :class="editButtonClass" :disabled="saving" aria-label="Edit vehicle details"
                                @click="transaction.vehicle_details ? openCorrectionDraft('vehicle') : editFranchiseRecord('vehicle', { ...vehicle, id: correctionEditors.vehicle_id })">
                                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                            </button>
                        </div>
                        <dl v-if="vehicle" class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2">
                            <template v-for="field in vehicleFields" :key="field.key">
                                <dt class="font-semibold text-slate-600">{{ field.label }}</dt>
                                <dd class="break-words">{{ vehicle[field.key] || 'Not recorded' }}</dd>
                            </template>
                        </dl>
                        <p v-else class="text-slate-600">No vehicle recorded for this filing.</p>
                    </section>
                    <section v-if="correction" class="space-y-2 rounded-xl border p-4" :class="correction.open ? 'border-red-200 bg-red-50' : 'border-slate-200 bg-slate-50'">
                        <h3 class="font-semibold" :class="correction.open ? 'text-red-800' : 'text-slate-800'">{{ correction.open ? 'Needs correction' : 'Previous correction' }}</h3>
                        <p class="text-slate-700">Returned by {{ correction.reviewer || 'Former staff member' }} · {{ new Date(correction.created_at).toLocaleString() }}</p>
                        <p class="whitespace-pre-wrap break-words text-slate-900">{{ correction.reason }}</p>
                        <form v-if="canResubmit" class="space-y-2" @submit.prevent="resubmit">
                            <p v-if="openFlags.length" class="text-red-800">Replace each attachment marked “Rescan requested” below.</p>
                            <p class="text-slate-700">Add any requested missing documents in Attachments before resubmitting.</p>
                            <label for="correction-remarks" class="block font-semibold">Remarks</label>
                            <textarea id="correction-remarks" ref="correctionRemarksInput" v-model="correctionRemarks" rows="2" maxlength="5000" :disabled="saving" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2"></textarea>
                            <p v-if="Object.keys(correctionEdits).length" class="text-slate-700">Your detail changes will be included when you resubmit.</p>
                            <p v-if="correctionError" role="alert" class="text-red-700">{{ correctionError }}</p>
                            <button type="submit" :disabled="saving || !readyToResubmit" class="admin-primary-button">{{ saving ? 'Resubmitting...' : 'Resubmit for review' }}</button>
                        </form>
                    </section>
                    <section class="space-y-3 rounded-xl border border-brand-100 bg-slate-50 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-slate-800">Report fields</h3>
                            <button v-if="canResubmit" type="button" :disabled="saving" :class="editButtonClass" aria-label="Edit correction remarks" @click="correctionRemarksInput?.focus()">
                                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                            </button>
                            <button v-else-if="canEditReportFields && !editingReport" type="button" :disabled="saving" class="admin-page-button" @click="editReportFields">Edit report fields</button>
                        </div>
                        <form v-if="editingReport" class="space-y-3" @submit.prevent="saveReportFields">
                            <fieldset :disabled="saving"><ReportFields v-model="reportFields" prefix="transaction-report" :errors="reportErrors" /></fieldset>
                            <p v-if="reportError" role="alert" class="text-sm text-red-700">{{ reportError }}</p>
                            <div class="flex flex-wrap justify-end gap-2">
                                <button type="button" :disabled="saving" class="admin-page-button" @click="editingReport = false">Cancel</button>
                                <button type="submit" :disabled="saving" class="admin-primary-button">{{ saving ? 'Saving...' : 'Save report fields' }}</button>
                            </div>
                        </form>
                        <dl v-else class="grid gap-3 sm:grid-cols-2">
                            <div class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">Remarks</dt><dd class="mt-1 whitespace-pre-line break-words">{{ transaction.remarks || 'Not recorded' }}</dd></div>
                        </dl>
                    </section>
                    <section v-if="transaction.approval_details" class="space-y-3 rounded-xl border border-brand-100 p-4">
                        <h3 class="font-semibold text-slate-800">Final approval details</h3>
                        <dl class="grid gap-3 sm:grid-cols-2">
                            <div v-for="field in approvalFields" :key="field.key">
                                <dt class="text-xs font-medium text-slate-600">{{ field.label }}</dt>
                                <dd class="break-words">{{ transaction.approval_details[field.key] }}</dd>
                            </div>
                        </dl>
                    </section>
                    <div v-if="transaction.certificate_issue_date" class="flex items-center justify-between gap-3">
                        <p><strong>Requested certificate issue date</strong> {{ correctionEdits.certificate_issue_date?.certificate_issue_date || transaction.certificate_issue_date }}</p>
                        <button v-if="canResubmit" type="button" :class="editButtonClass" :disabled="saving" aria-label="Edit requested certificate issue date" @click="openCorrectionDraft('certificate_issue_date')">
                            <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                        </button>
                    </div>
                    <button v-if="canApprove" type="button" :disabled="saving" class="admin-primary-button" @click="openApproval">Approve</button>
                    <form v-if="nextStatuses.length" class="space-y-2 rounded-lg border border-brand-100 p-3" @submit.prevent="updateStatus">
                        <label for="next-transaction-status" class="block font-semibold">Change status</label>
                        <div class="flex flex-wrap gap-2">
                            <select id="next-transaction-status" v-model="selectedStatus" :disabled="saving" class="rounded-lg border border-brand-300 px-3 py-2">
                                <option value="" disabled>Select a status</option>
                                <option v-for="status in nextStatuses" :key="status" :value="status">{{ status === 'approved' ? approvalLabel() : statusLabels[status] }}</option>
                            </select>
                            <button type="submit" :disabled="saving || !selectedStatus || (selectedStatus === 'rejected' && !reason.trim())" class="rounded-lg bg-brand-900 px-3 py-2 font-semibold text-white disabled:opacity-50">{{ saving ? 'Saving...' : selectedStatus === 'approved' ? approvalLabel() : selectedStatus === 'rejected' ? statusLabels.rejected : 'Update status' }}</button>
                        </div>
                        <div v-if="selectedStatus === 'rejected'" class="space-y-1.5">
                            <label for="transaction-correction-reason" class="block font-semibold">What needs correcting?</label>
                            <textarea id="transaction-correction-reason" v-model="reason" rows="3" required maxlength="5000" :disabled="saving" placeholder="For example, the franchise certificate is blurry. Please scan it again." class="w-full rounded-lg border border-red-200 px-3 py-2"></textarea>
                            <p v-if="transaction.attachments.length" class="text-slate-600">Select the documents that need rescanning in the attachments list below.</p>
                        </div>
                        <p v-if="reviewRestriction" class="text-gray-600">{{ reviewRestriction }}</p>
                        <p v-if="selectedStatus === 'approved' && !transaction.first_approved_at" class="text-gray-600">A second staff account must complete the review.</p>
                        <p v-else-if="selectedStatus === 'approved'" class="text-gray-600">Transactions in a batch can be endorsed together once each has two staff approvals.</p>
                        <p v-if="statusError" role="alert" class="text-red-600">{{ statusError }}</p>
                    </form>
                    <section v-if="transaction.renewal" class="space-y-2 rounded-xl border border-brand-100 p-4">
                        <div class="flex items-center justify-between gap-3">
                            <h3 class="font-semibold text-slate-800">Renewal</h3>
                            <button v-if="canResubmit" type="button" :class="editButtonClass" :disabled="saving" aria-label="Edit requested renewal dates" @click="openCorrectionDraft('renewal')">
                                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                            </button>
                        </div>
                        <p>Previous expiration: {{ transaction.renewal.previous_expiration_date?.slice(0, 10) }}</p>
                        <p>Requested renewal: {{ correctionEdits.renewal?.renewal_date || transaction.renewal.renewal_date?.slice(0, 10) }}</p>
                        <p>Requested expiration: {{ correctionEdits.renewal?.new_expiration_date || transaction.renewal.new_expiration_date?.slice(0, 10) }}</p>
                    </section>
                    <section v-if="transaction.amendment" class="space-y-2 rounded-xl border border-brand-100 p-4">
                        <h3 class="font-semibold text-slate-800">Amendment</h3>
                        <p v-if="transaction.amendment.reason">{{ transaction.amendment.reason }}</p>
                        <p v-if="transaction.amendment.owner">Owner: {{ formatOwnerName(transaction.amendment.owner) }}</p>
                        <p v-if="transaction.amendment.vehicle">Vehicle: {{ amendmentVehicleLabel(transaction.amendment.vehicle) }}</p>
                        <dl v-if="transaction.amendment.changes.length" class="divide-y divide-brand-100">
                            <div v-for="change in transaction.amendment.changes" :key="change.id" class="space-y-1 py-2">
                                <dt class="font-medium">{{ amendmentFieldLabel(change.field_name) }}</dt>
                                <dd class="grid grid-cols-2 gap-3">
                                    <div><span class="block text-xs text-slate-600">At filing</span>{{ change.old_value ?? '—' }}</div>
                                    <div><span class="block text-xs text-slate-600">Proposed</span>{{ change.new_value ?? '—' }}</div>
                                </dd>
                            </div>
                        </dl>
                    </section>
            </TransactionAttachments>
        </dialog>
        <EditFranchiseSection ref="sectionEditor" @saved="franchiseRecordSaved" />
        <dialog ref="draftDialog" aria-labelledby="correction-draft-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto p-0">
            <form @submit.prevent="saveCorrectionDraft">
                <header class="admin-panel-header">
                    <h2 id="correction-draft-title" class="text-lg font-bold text-brand-900">{{ draftEditor.title }}</h2>
                </header>
                <fieldset class="grid gap-4 p-5 sm:grid-cols-2">
                    <Field v-for="field in draftEditor.fields" :key="field.key" v-model="draft[field.key]"
                        :name="draftKind === 'certificate_issue_date' ? 'details.certificate_issue_date' : `details.${draftKind}.${field.key}`"
                        :label="field.label" :type="field.type" :required="field.required" :options="field.key === 'liner_id' ? linerOptions : undefined"
                        :errors="correctionFieldErrors" />
                </fieldset>
                <footer class="flex justify-end gap-2 border-t border-brand-100 bg-slate-50 p-4">
                    <button type="button" class="admin-page-button" @click="draftDialog.close()">Cancel</button>
                    <button type="submit" class="admin-primary-button">Save for resubmission</button>
                </footer>
            </form>
        </dialog>
        <dialog ref="approvalDialog" aria-labelledby="final-approval-title" class="admin-dialog fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto p-0" @cancel.prevent="!saving && approvalDialog.close()">
            <form @submit.prevent="approve">
                <header class="admin-panel-header">
                    <h2 id="final-approval-title" class="text-lg font-bold text-brand-900">Approve transaction</h2>
                    <p v-if="transaction?.franchise" class="mt-1 text-sm text-slate-600">{{ transaction.franchise.franchise_number }}</p>
                </header>
                <fieldset :disabled="saving" class="grid gap-4 p-5 sm:grid-cols-2">
                    <p v-if="approvalError" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-700 sm:col-span-2">{{ approvalError }}</p>
                    <Field v-for="field in approvalFields" :key="field.key" v-model="approvalDetails[field.key]" :name="field.key" :label="field.label" :type="field.type" :errors="approvalErrors" required />
                    <p v-if="releasesSticker" class="text-sm text-slate-600 sm:col-span-2">Approval records the sticker release for the current year.</p>
                    <p v-if="transaction?.amendment?.transfer" class="text-sm text-slate-600 sm:col-span-2">The ownership transfer<template v-if="transaction.substitution"> and vehicle replacement</template> will take effect on the transfer date.</p>
                </fieldset>
                <footer class="flex justify-end gap-2 border-t border-brand-100 bg-slate-50 p-4">
                    <button type="button" :disabled="saving" class="admin-page-button" @click="approvalDialog.close()">Cancel</button>
                    <button type="submit" :disabled="saving" class="admin-primary-button">{{ saving ? 'Approving...' : 'Approve transaction' }}</button>
                </footer>
            </form>
        </dialog>
    </Teleport>
</template>
