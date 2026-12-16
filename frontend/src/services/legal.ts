import api from '@/services/api'
import type { ConsentSummary, LegalDocumentInfo, LegalDocumentKey, LegalDocumentText } from '@/types'

/** The notices are public: readable before anyone signs up. */
export function fetchLegalIndex() {
  return api.get<LegalDocumentInfo[]>('/legal').then((r) => r.data)
}

export function fetchLegalDocument(document: LegalDocumentKey) {
  return api.get<LegalDocumentText>(`/legal/${document}`).then((r) => r.data)
}

export function fetchConsents() {
  return api.get<ConsentSummary>('/me/consents').then((r) => r.data)
}

/** `documents` maps each notice to the version that was shown. A version that is no longer current is refused. */
export function acceptDocuments(documents: Record<string, string>) {
  return api.post<ConsentSummary>('/me/consents', { documents }).then((r) => r.data)
}
