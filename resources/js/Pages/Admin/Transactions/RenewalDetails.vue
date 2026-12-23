<script setup>
import { computed, ref } from 'vue'
import { Pencil, Plus } from 'lucide-vue-next'
import { formatOwnerName as ownerName } from '@/lib/formatOwnerName'
import AssignVehicle from '../Franchise/AssignVehicle.vue'
import EditFranchiseSection from '../Franchise/EditFranchiseSection.vue'

const emit = defineEmits(['saved'])
const fields = defineModel({ type: Object, required: true })
const props = defineProps({
    details: { type: Object, required: true },
    errors: { type: Object, required: true },
    franchiseReference: { type: String, required: true },
    disabled: Boolean,
    readOnly: Boolean,
})
const sectionEditor = ref(null)
const assignVehicleOpen = ref(false)

const vehicleDetails = [
    { name: 'make_type', label: 'Make / type' },
    { name: 'plate_number', label: 'Plate number', max: 20 },
    { name: 'mv_file_no', label: 'MV File No.', max: 50 },
    { name: 'motor_number', label: 'Motor number' },
    { name: 'chassis_number', label: 'Chassis number' },
]
const canEditFranchise = computed(() => !props.readOnly && props.details.can_edit_franchise)
const canEditVehicle = computed(() => !props.readOnly && props.details.can_update_vehicle)
const canFillTTFO = computed(() => canEditFranchise.value && !props.details.franchise.ttfo_number?.trim())
const editButtonClass = 'inline-flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold text-brand-900 hover:bg-brand-50 focus-visible:outline-2 focus-visible:outline-brand-600 disabled:opacity-50'

function canFillVehicleField(name, vehicle) {
    return (name === 'plate_number' || name === 'mv_file_no')
        && canEditVehicle.value && props.details.vehicles.length === 1 && !vehicle[name]?.trim()
}

function editFranchise() {
    const franchise = props.details.franchise
    sectionEditor.value.show('franchise', {
        ...franchise,
        status: franchise.recorded_status ?? franchise.status,
        ttfo_number: canFillTTFO.value ? fields.value.ttfo_number : franchise.ttfo_number,
    }, props.franchiseReference)
}

function editVehicle(vehicle) {
    sectionEditor.value.show('vehicle', {
        ...vehicle,
        id: vehicle.edit_id,
        plate_number: canFillVehicleField('plate_number', vehicle) ? fields.value.plate_number : vehicle.plate_number,
        mv_file_no: canFillVehicleField('mv_file_no', vehicle) ? fields.value.mv_file_no : vehicle.mv_file_no,
    }, props.franchiseReference)
}
</script>

<template>
    <section aria-labelledby="renewal-details-title" class="space-y-4 rounded-xl border border-brand-100 p-4 text-sm">
        <div class="flex items-center justify-between gap-3">
            <h3 id="renewal-details-title" class="font-semibold text-brand-900">{{ readOnly ? 'FRANCHISE DETAILS' : 'RENEWAL DETAILS' }}</h3>
            <button v-if="canEditFranchise" type="button" :class="editButtonClass" :disabled="disabled" aria-label="Edit franchise details" @click="editFranchise">
                <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
            </button>
        </div>
        <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
            <div>
                <dt class="font-medium text-slate-600">Franchise number</dt>
                <dd class="mt-1 break-words text-slate-900">{{ details.franchise.franchise_number }}</dd>
            </div>
            <div>
                <dt class="font-medium text-slate-600">Status</dt>
                <dd class="mt-1 capitalize text-slate-900">{{ details.franchise.status }}</dd>
            </div>
            <div>
                <dt class="font-medium text-slate-600">Date issued</dt>
                <dd class="mt-1 text-slate-900">{{ details.franchise.date_issued?.slice(0, 10) || 'Not recorded' }}</dd>
            </div>
            <div>
                <dt class="font-medium text-slate-600">Expiration date</dt>
                <dd class="mt-1 text-slate-900">{{ details.franchise.expiration_date?.slice(0, 10) || 'Not recorded' }}</dd>
            </div>
            <div class="col-span-2">
                <dt class="font-medium text-slate-600">
                    <label v-if="canFillTTFO" for="renewal-ttfo-number">TTFO No.</label>
                    <template v-else>TTFO No.</template>
                </dt>
                <dd class="mt-1 text-slate-900">
                    <input v-if="canFillTTFO" id="renewal-ttfo-number" v-model="fields.ttfo_number" type="text" maxlength="50" :aria-invalid="!!errors['renewal_details.ttfo_number']" aria-describedby="renewal-ttfo-error" class="w-full rounded-lg border border-brand-200 px-3 py-2" />
                    <span v-else class="break-words">{{ details.franchise.ttfo_number?.trim() || 'Not recorded' }}</span>
                    <p id="renewal-ttfo-error" v-if="errors['renewal_details.ttfo_number']" role="alert" class="mt-1 text-red-700">{{ errors['renewal_details.ttfo_number'] }}</p>
                </dd>
            </div>
        </dl>

        <div class="space-y-3 border-t border-brand-100 pt-3">
            <div v-for="ownership in details.current_ownerships" :key="ownership.id" class="space-y-2">
                <div class="flex items-center justify-between gap-3">
                    <h4 class="font-semibold text-slate-800">Current owner</h4>
                    <button v-if="canEditFranchise" type="button" :class="editButtonClass" :disabled="disabled" :aria-label="`Edit owner ${ownerName(ownership.owner)}`" @click="sectionEditor.show('owner', ownership, franchiseReference)">
                        <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                    </button>
                </div>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
                    <div>
                        <dt class="font-medium text-slate-600">Name</dt>
                        <dd class="mt-1 break-words text-slate-900">{{ ownerName(ownership.owner) }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-slate-600">Contact number</dt>
                        <dd class="mt-1 break-words text-slate-900">{{ ownership.owner.contact_number || 'Not recorded' }}</dd>
                    </div>
                    <div v-if="readOnly && ownership.owner.address" class="col-span-2">
                        <dt class="font-medium text-slate-600">Address</dt>
                        <dd class="mt-1 break-words text-slate-900">{{ ownership.owner.address }}</dd>
                    </div>
                </dl>
            </div>
            <template v-if="!details.current_ownerships.length">
                <h4 class="font-semibold text-slate-800">Current owner</h4>
                <p class="break-words text-slate-900">{{ details.owners.join(', ') || 'No current owner recorded' }}</p>
            </template>
        </div>

        <div class="space-y-3 border-t border-brand-100 pt-3">
            <template v-if="!details.vehicles.length">
                <div class="flex items-center justify-between gap-3">
                    <h4 class="font-semibold text-slate-800">Current vehicle</h4>
                    <button v-if="!readOnly && details.franchise.id" type="button" :class="editButtonClass" :disabled="disabled" @click="assignVehicleOpen = true">
                        <Plus aria-hidden="true" class="h-3.5 w-3.5" /> Add vehicle
                    </button>
                </div>
                <p class="text-slate-600">No current vehicle assigned.</p>
                <AssignVehicle v-if="!readOnly && details.franchise.id" v-model:open="assignVehicleOpen" :franchise="details.franchise" @assigned="emit('saved', 'vehicle')" />
            </template>
            <div v-for="vehicle in details.vehicles" :key="vehicle.id" class="space-y-2">
                <div class="flex items-center justify-between gap-3">
                    <h4 class="font-semibold text-slate-800">Current vehicle</h4>
                    <button v-if="canEditVehicle && vehicle.edit_id" type="button" :class="editButtonClass" :disabled="disabled" :aria-label="`Edit vehicle ${vehicle.plate_number || vehicle.make_type}`" @click="editVehicle(vehicle)">
                        <Pencil aria-hidden="true" class="h-3.5 w-3.5" /> Edit
                    </button>
                </div>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
                    <div v-for="field in vehicleDetails" :key="field.name">
                        <dt class="font-medium text-slate-600">
                            <label v-if="canFillVehicleField(field.name, vehicle)" :for="`renewal-${field.name}`">{{ field.label }}</label>
                            <template v-else>{{ field.label }}</template>
                        </dt>
                        <dd class="mt-1 text-slate-900">
                            <input v-if="canFillVehicleField(field.name, vehicle)" :id="`renewal-${field.name}`" v-model="fields[field.name]" type="text" :maxlength="field.max" :aria-invalid="!!errors[`renewal_details.${field.name}`]" :aria-describedby="errors[`renewal_details.${field.name}`] ? `renewal-${field.name}-error` : undefined" class="w-full rounded-lg border border-brand-200 px-3 py-2" />
                            <span v-else class="break-words">{{ vehicle[field.name]?.trim() || 'Not recorded' }}</span>
                            <p v-if="canFillVehicleField(field.name, vehicle) && errors[`renewal_details.${field.name}`]" :id="`renewal-${field.name}-error`" role="alert" class="mt-1 text-red-700">{{ errors[`renewal_details.${field.name}`] }}</p>
                        </dd>
                    </div>
                </dl>
            </div>
            <p v-if="errors['renewal_details.vehicle_id']" role="alert" class="text-red-700">{{ errors['renewal_details.vehicle_id'] }}</p>
        </div>
        <Teleport v-if="!readOnly" to="body">
            <EditFranchiseSection ref="sectionEditor" @saved="emit('saved', $event)" />
        </Teleport>
    </section>
</template>
