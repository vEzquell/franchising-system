export const transactionTypes = [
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

const attachmentRequirements = {
    renewal: [
        'provisional_authority',
        'original_franchise_certificate',
        'LTO_OR_CR_Authorization',
        'cedula',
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
        'other_documents',
    ],
    sticker: [
        // 'sticker_application_form',
        // 'inspection_form',
        // 'original_franchise_certificate',
        'LTO_OR_CR_Authorization',
        'cedula',
        'toda_certificate',
        'drivers_license',
        'government_id',
        'other_documents',
    ],
    transfer: [
        'provisional_authority',
        'affidavit_of_undertaking',
        'LTO_OR_CR_Authorization',
        'valid_government_id_previous_owner',
        'deed_of_conveyance',
        'other_documents',
    ],
    substitution: [
        // 'application_form',
        // 'original_franchise_certificate',
        // 'inspection_form',
        // 'certificate_of_roadworthiness',
        'provisional_authority',
        'affidavit_of_undertaking',
        'LTO_OR_CR_Authorization',
        'deed_of_conveyance',
        'insurance_policy',
        '4_sides_photo_of_vehicle',
        'other_documents',
    ],
}

export function attachmentRequirementsFor(type) {
    const types = transactionTypes.find(option => option.value === type)?.types ?? [type]
    const keys = types.flatMap(value => Object.hasOwn(attachmentRequirements, value) ? attachmentRequirements[value] : [])
    return [...new Set(keys)].map(key => ({ key, label: key.replaceAll('_', ' ').replace(/\b[a-z]/g, letter => letter.toUpperCase()) }))
}
