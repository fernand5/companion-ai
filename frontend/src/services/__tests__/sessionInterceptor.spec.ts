import { AxiosError, type AxiosAdapter } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import api from '@/services/api'

/** What the response interceptor does to the saved token for each kind of failure. */
function failWith(status: number | null, code?: string): AxiosAdapter {
  return async (config) => {
    if (status === null) throw new AxiosError('boom', code ?? 'ERR_NETWORK', config)
    throw new AxiosError('boom', 'ERR_BAD_RESPONSE', config, null, { status, statusText: '', headers: {}, config, data: {} })
  }
}

describe('the response interceptor', () => {
  const original = api.defaults.adapter
  const unauthorized = vi.fn()

  beforeEach(() => {
    localStorage.setItem('auth_token', 'saved-token')
    unauthorized.mockReset()
    window.addEventListener('auth:unauthorized', unauthorized)
  })

  afterEach(() => {
    api.defaults.adapter = original
    window.removeEventListener('auth:unauthorized', unauthorized)
  })

  it.each([
    ['no network', null, undefined],
    ['a timeout', null, 'ECONNABORTED'],
    ['a 429', 429, undefined],
    ['a 500', 500, undefined],
    ['a 502', 502, undefined],
    ['a 503', 503, undefined],
    ['a 403', 403, undefined],
  ])('keeps the saved token on %s', async (_name, status, code) => {
    api.defaults.adapter = failWith(status, code)

    await expect(api.get('/me')).rejects.toBeTruthy()

    expect(localStorage.getItem('auth_token')).toBe('saved-token')
    expect(unauthorized).not.toHaveBeenCalled()
  })

  it('removes it, and says so, only on a 401', async () => {
    api.defaults.adapter = failWith(401)

    await expect(api.get('/me')).rejects.toBeTruthy()

    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(unauthorized).toHaveBeenCalledTimes(1)
  })

  it('sends the saved token with every request (the server alone decides whether it is good)', async () => {
    let header: unknown
    api.defaults.adapter = async (config) => {
      header = config.headers.Authorization

      return { data: {}, status: 200, statusText: 'OK', headers: {}, config }
    }

    await api.get('/profile')

    expect(header).toBe('Bearer saved-token')
  })
})
