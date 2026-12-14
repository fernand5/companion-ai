/**
 * An id for one intended save. The server stores a request id once, so a retry of the same entry (after a lost
 * response, say) cannot create a second record. A changed entry is a new intention and gets a new id, and so does
 * the next save after a success: doing the same workout twice stays two workouts.
 */
export function useRequestId() {
  let current: { body: string; id: string } | null = null

  return {
    idFor(payload: unknown): string {
      const body = JSON.stringify(payload)
      if (!current || current.body !== body) current = { body, id: newRequestId() }

      return current.id
    },
    settle() {
      current = null
    },
  }
}

/** A random UUID. `crypto.randomUUID` only exists on https and localhost; this app is also opened over a LAN address. */
function newRequestId(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID()

  const bytes = crypto.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6]! & 0x0f) | 0x40
  bytes[8] = (bytes[8]! & 0x3f) | 0x80
  const hex = [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('')

  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}
