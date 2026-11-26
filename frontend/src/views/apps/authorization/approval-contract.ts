export function approvalResult(status: string): string {
  switch (status) {
    case 'pending': return 'Vote recorded. Further approval required.'
    case 'approved': return 'Request approved.'
    case 'rejected': return 'Request rejected.'
    case 'invalidated': return 'Request invalidated. No expansion applied.'
    case 'expired': return 'Request expired. No expansion applied.'
    default: return `Server returned status: ${status}. Refresh before continuing.`
  }
}
