import { describe, expect, it } from 'vitest'

import { classifyApiFailure, isRetryable } from '@/utils/apiFailure'

describe('classifyApiFailure', () => {
  it('only a 401 is a confirmed end of the session', () => {
    expect(classifyApiFailure({ response: { status: 401 } }).kind).toBe('unauthorized')
  })

  it('tells a network failure, a timeout, a 429 and a 5xx apart from it', () => {
    expect(classifyApiFailure({ code: 'ERR_NETWORK' }).kind).toBe('network')
    expect(classifyApiFailure(new Error('Network Error')).kind).toBe('network')
    expect(classifyApiFailure({ code: 'ECONNABORTED' }).kind).toBe('timeout')
    expect(classifyApiFailure({ code: 'ETIMEDOUT' }).kind).toBe('timeout')
    expect(classifyApiFailure({ response: { status: 429, headers: { 'retry-after': '12' } } })).toEqual({ kind: 'rate_limited', status: 429, retryAfter: 12 })
    expect(classifyApiFailure({ response: { status: 503 } }).kind).toBe('server')
    expect(classifyApiFailure({ response: { status: 502 } }).kind).toBe('server')
    expect(classifyApiFailure({ response: { status: 422 } }).kind).toBe('other')
  })

  it('ignores a message that merely says "unauthorized"', () => {
    expect(classifyApiFailure({ message: 'Unauthorized', code: 'ERR_NETWORK' }).kind).toBe('network')
    expect(classifyApiFailure({ response: { status: 500, data: { message: 'Unauthenticated.' } } }).kind).toBe('server')
  })

  it('treats a missing or malformed Retry-After as unknown', () => {
    expect(classifyApiFailure({ response: { status: 429, headers: {} } }).retryAfter).toBeNull()
    expect(classifyApiFailure({ response: { status: 429, headers: { 'retry-after': 'soon' } } }).retryAfter).toBeNull()
  })

  it('says which failures are worth retrying', () => {
    for (const e of [{ code: 'ERR_NETWORK' }, { code: 'ECONNABORTED' }, { response: { status: 429 } }, { response: { status: 500 } }]) {
      expect(isRetryable(classifyApiFailure(e))).toBe(true)
    }
    for (const e of [{ response: { status: 401 } }, { response: { status: 403 } }, { response: { status: 404 } }]) {
      expect(isRetryable(classifyApiFailure(e))).toBe(false)
    }
  })
})
