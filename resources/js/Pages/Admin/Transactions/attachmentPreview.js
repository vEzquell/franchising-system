export function orderPreviewAttachments(attachments) {
    const priorities = { provisional_authority: 0, original_franchise_certificate: 1 }

    return [...attachments].sort((left, right) =>
        (priorities[left.document_key] ?? 2) - (priorities[right.document_key] ?? 2),
    )
}
