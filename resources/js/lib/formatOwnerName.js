function withTrailingPeriod(value) {
    const namePart = value?.trimStart().replace(/[.\s]+$/, '')

    return namePart ? `${namePart}.` : null
}

export function formatOwnerName(owner) {
    return [owner?.first_name, withTrailingPeriod(owner?.middle_name), owner?.last_name, withTrailingPeriod(owner?.suffix)]
        .filter(Boolean)
        .join(' ')
        .toUpperCase()
}
