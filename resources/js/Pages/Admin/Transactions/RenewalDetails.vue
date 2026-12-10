<script setup>
import { computed } from 'vue'

const fields = defineModel({ type: Object, required: true })
const props = defineProps({
    details: { type: Object, required: true },
    errors: { type: Object, required: true },
})

const vehicleDetails = [
    { name: 'make_type', label: 'Make / type' },
    { name: 'plate_number', label: 'Plate number', max: 20 },
    { name: 'mv_file_no', label: 'MV File No.', max: 50 },
    { name: 'motor_number', label: 'Motor number' },
    { name: 'chassis_number', label: 'Chassis number' },
]
const canFillTTFO = computed(() => props.details.can_edit_missing && !props.details.franchise.ttfo_number?.trim())

function canFillVehicleField(field, vehicle) {
    return field.max && props.details.can_edit_missing && props.details.vehicles.length === 1 && !vehicle[field.name]?.trim()
}
</script>

<template>
    <section aria-labelledby="renewal-details-title" class="space-y-4 rounded-xl border border-blue-100 p-4 text-sm">
        <h3 id="renewal-details-title" class="font-semibold text-[#0D47A1]">Renewal details</h3>
        <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
            <div class="col-span-2">
                <dt class="font-medium text-slate-600">Current owner</dt>
                <dd class="mt-1 break-words text-slate-900">{{ details.owners.join(', ') || 'No current owner recorded' }}</dd>
            </div>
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
                    <input v-if="canFillTTFO" id="renewal-ttfo-number" v-model="fields.ttfo_number" type="text" maxlength="50" :aria-invalid="!!errors['renewal_details.ttfo_number']" aria-describedby="renewal-ttfo-error" class="w-full rounded-lg border border-blue-200 px-3 py-2" />
                    <span v-else class="break-words">{{ details.franchise.ttfo_number?.trim() || 'Not recorded' }}</span>
                    <p id="renewal-ttfo-error" v-if="errors['renewal_details.ttfo_number']" role="alert" class="mt-1 text-red-700">{{ errors['renewal_details.ttfo_number'] }}</p>
                </dd>
            </div>
        </dl>

        <div class="space-y-3 border-t border-blue-100 pt-3">
            <h4 class="font-semibold text-slate-800">{{ details.vehicles.length > 1 ? 'Current vehicles' : 'Current vehicle' }}</h4>
            <p v-if="!details.vehicles.length" class="text-slate-600">No current vehicle assigned.</p>
            <dl v-for="vehicle in details.vehicles" :key="vehicle.id" class="grid grid-cols-2 gap-x-4 gap-y-3">
                <div v-for="field in vehicleDetails" :key="field.name">
                    <dt class="font-medium text-slate-600">
                        <label v-if="canFillVehicleField(field, vehicle)" :for="`renewal-${field.name}`">{{ field.label }}</label>
                        <template v-else>{{ field.label }}</template>
                    </dt>
                    <dd class="mt-1 text-slate-900">
                        <input v-if="canFillVehicleField(field, vehicle)" :id="`renewal-${field.name}`" v-model="fields[field.name]" type="text" :maxlength="field.max" :aria-invalid="!!errors[`renewal_details.${field.name}`]" :aria-describedby="`renewal-${field.name}-error`" class="w-full rounded-lg border border-blue-200 px-3 py-2" />
                        <span v-else class="break-words">{{ vehicle[field.name]?.trim() || 'Not recorded' }}</span>
                        <p v-if="errors[`renewal_details.${field.name}`]" :id="`renewal-${field.name}-error`" role="alert" class="mt-1 text-red-700">{{ errors[`renewal_details.${field.name}`] }}</p>
                    </dd>
                </div>
            </dl>
            <p v-if="errors['renewal_details.vehicle_id']" role="alert" class="text-red-700">{{ errors['renewal_details.vehicle_id'] }}</p>
        </div>
    </section>
</template>
