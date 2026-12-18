export const amendmentFields = {
    owner: {
        first_name: 'First name',
        middle_name: 'Middle name',
        last_name: 'Last name',
        suffix: 'Suffix',
        address: 'Address',
        contact_number: 'Contact number',
    },
    vehicle: {
        make_type: 'Make / model',
        plate_number: 'Plate number',
        motor_number: 'Motor number',
        chassis_number: 'Chassis number',
        mv_file_no: 'MV File No.',
    },
}

export function amendmentFieldLabel(fieldName) {
    const [group, field] = fieldName.split('.')
    if (amendmentFields[group]?.[field]) {
        return `${group === 'owner' ? 'Owner' : 'Vehicle'} ${amendmentFields[group][field]}`
    }

    return fieldName.replaceAll('_', ' ').replace(/^./, letter => letter.toUpperCase())
}

export function amendmentVehicleLabel(vehicle) {
    return [vehicle.make_type, vehicle.plate_number, vehicle.motor_number].filter(Boolean).join(' · ') || 'Vehicle with no identifying details'
}
