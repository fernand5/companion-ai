import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import * as authService from '@/services/auth'
import { RESTORE_DELAYS_MS, useAuthStore } from '@/stores/auth'
import { makeUser } from '@/test/fixtures'

vi.mock('@/services/auth', () => ({ register: vi.fn(), login: vi.fn(), logout: vi.fn(), me: vi.fn() }))

const failure = (status?: number, extra: Record<string, unknown> = {}) => (status ? { response: { status, headers: {} }, ...extra } : { code: 'ERR_NETWORK', ...extra })

describe('restoring a saved session on page load', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    localStorage.clear()
    localStorage.setItem('auth_token', 'saved-token')
    vi.mocked(authService.me).mockReset()
    vi.mocked(authService.logout).mockReset()
  })

  afterEach(() => vi.useRealTimers())

  async function restore() {
    const auth = useAuthStore()
    const done = auth.fetchCurrentUser()
    await vi.runAllTimersAsync()
    await done

    return auth
  }

  it('a valid token is confirmed by the server and then shows the app', async () => {
    vi.mocked(authService.me).mockResolvedValue(makeUser())

    const auth = await restore()

    expect(auth.sessionState).toBe('verified')
    expect(auth.isVerified).toBe(true)
    expect(auth.user?.email).toBe('alonso@example.com')
  })

  it.each([
    ['the network is down', failure(), 'network'],
    ['the request timed out', failure(undefined, { code: 'ECONNABORTED' }), 'timeout'],
    ['the server is rate limiting', failure(429), 'rate_limited'],
    ['the server fails', failure(503), 'server'],
    ['the gateway fails', failure(502), 'server'],
  ])('keeps the session when %s, and shows nothing protected', async (_name, error, kind) => {
    vi.mocked(authService.me).mockRejectedValue(error)

    const auth = await restore()

    expect(localStorage.getItem('auth_token')).toBe('saved-token')
    expect(auth.token).toBe('saved-token')
    expect(auth.sessionState).toBe('unverified')
    expect(auth.reconnectReason).toBe(kind)
    // Cached state never authorizes anything: the app is not shown, and no account was loaded.
    expect(auth.isVerified).toBe(false)
    expect(auth.user).toBeNull()
    expect(auth.initializing).toBe(false)
    // The client is told to try, not to give up.
    expect(authService.me).toHaveBeenCalledTimes(RESTORE_DELAYS_MS.length)
  })

  it('a confirmed 401 ends the session at once, with no retries', async () => {
    vi.mocked(authService.me).mockRejectedValue(failure(401))

    const auth = await restore()

    expect(auth.sessionState).toBe('signed_out')
    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(auth.token).toBeNull()
    expect(authService.me).toHaveBeenCalledTimes(1)
  })

  it('recovers by itself when a retry within the same load succeeds', async () => {
    vi.mocked(authService.me).mockRejectedValueOnce(failure()).mockResolvedValue(makeUser())

    const auth = await restore()

    expect(auth.sessionState).toBe('verified')
    expect(localStorage.getItem('auth_token')).toBe('saved-token')
  })

  it('"Try again" after an outage restores the session without a new login', async () => {
    vi.mocked(authService.me).mockRejectedValue(failure(503))
    const auth = await restore()
    expect(auth.sessionState).toBe('unverified')

    vi.mocked(authService.me).mockResolvedValue(makeUser())
    await auth.retry()

    expect(auth.sessionState).toBe('verified')
    expect(auth.user?.id).toBe(1)
    expect(authService.login).not.toHaveBeenCalled()
  })

  it('"Try again" that finds the token really expired ends the session', async () => {
    vi.mocked(authService.me).mockRejectedValue(failure())
    const auth = await restore()

    vi.mocked(authService.me).mockRejectedValue(failure(401))
    await auth.retry()

    expect(auth.sessionState).toBe('signed_out')
    expect(localStorage.getItem('auth_token')).toBeNull()
  })

  it('a second retry while one is running is ignored', async () => {
    vi.mocked(authService.me).mockRejectedValue(failure())
    const auth = await restore()

    let release!: (u: ReturnType<typeof makeUser>) => void
    vi.mocked(authService.me).mockReset()
    vi.mocked(authService.me).mockReturnValue(new Promise((resolve) => (release = resolve)))
    const first = auth.retry()
    await auth.retry()

    expect(authService.me).toHaveBeenCalledTimes(1)
    release(makeUser())
    await first
    expect(auth.isVerified).toBe(true)
  })

  it('a server-named wait (Retry-After) is honoured, within reason', async () => {
    vi.mocked(authService.me).mockRejectedValueOnce({ response: { status: 429, headers: { 'retry-after': '2' } } }).mockResolvedValue(makeUser())

    const auth = useAuthStore()
    const done = auth.fetchCurrentUser()
    await vi.advanceTimersByTimeAsync(1999)
    expect(authService.me).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(10)
    await done

    expect(authService.me).toHaveBeenCalledTimes(2)
    expect(auth.sessionState).toBe('verified')
  })

  it('no token at all is simply signed out, with no request', async () => {
    localStorage.clear()
    setActivePinia(createPinia())

    const auth = await restore()

    expect(auth.sessionState).toBe('signed_out')
    expect(authService.me).not.toHaveBeenCalled()
  })

  it('signing out from the reconnect screen forgets the token even when the server cannot be told', async () => {
    vi.mocked(authService.me).mockRejectedValue(failure())
    const auth = await restore()
    vi.mocked(authService.logout).mockRejectedValue(failure())

    await auth.signOutHere()

    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(auth.sessionState).toBe('signed_out')
  })
})
