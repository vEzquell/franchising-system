export function preferredAttachment(attachments, documentKey) {
    return attachments.find(attachment => documentKey(attachment) === 'provisional_authority')
        ?? attachments.find(attachment => documentKey(attachment) === 'original_franchise_certificate')
        ?? attachments[0]
}
