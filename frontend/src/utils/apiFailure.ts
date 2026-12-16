/**
 * What kind of failure an API call was, decided from the response and nothing else (never from message text).
 *
 *  - `unauthorized`: the server answered 401. Only this proves a session is over.
 *  - `rate_limited`: 429. `retryAfter` is the server's wait in seconds when it said so.
 *  - `server`: 5xx.
 *  - `timeout`: the request was abandoned because no answer came in time.
 *  - `network`: no response at all (offline, DNS, connection dropped).
 *  - `other`: any other status (403, 404, 422...).
 */
export type ApiFailureKind = 'unauthorized' | 'rate_limited' | 'server' | 'timeout' | 'network' | 'other'

export interface ApiFailure {
  kind: ApiFailureKind
  status: number | null
  /** Seconds the server asked to wait (Retry-After), when it did. */
  retryAfter: number | null
}

interface AxiosLike {
  code?: string
  response?: { status?: number; headers?: Record<string, unknown> }
}

export function classifyApiFailure(error: unknown): ApiFailure {
  const e = (error ?? {}) as AxiosLike
  const status = e.response?.status ?? null

  if (status === 401) return { kind: 'unauthorized', status, retryAfter: null }

  if (status === 429) {
    const header = Number(e.response?.headers?.['retry-after'])

    return { kind: 'rate_limited', status, retryAfter: Number.isFinite(header) && header > 0 ? header : null }
  }

  if (status !== null && status >= 500) return { kind: 'server', status, retryAfter: null }
  if (status !== null) return { kind: 'other', status, retryAfter: null }
  if (e.code === 'ECONNABORTED' || e.code === 'ETIMEDOUT') return { kind: 'timeout', status: null, retryAfter: null }

  return { kind: 'network', status: null, retryAfter: null }
}

/** Whether trying the same request again, later, can reasonably succeed. */
export function isRetryable(failure: ApiFailure): boolean {
  return failure.kind === 'network' || failure.kind === 'timeout' || failure.kind === 'server' || failure.kind === 'rate_limited'
}
