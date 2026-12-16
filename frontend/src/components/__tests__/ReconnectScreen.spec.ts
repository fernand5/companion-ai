import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'

import ReconnectScreen from '@/components/ReconnectScreen.vue'
import * as authService from '@/services/auth'
import { useAuthStore } from '@/stores/auth'
import { makeUser } from '@/test/fixtures'

vi.mock('@/services/auth', () => ({ me: vi.fn(), logout: vi.fn() }))

const router = () => createRouter({ history: createMemoryHistory(), routes: [{ path: '/login', name: 'login', component: { template: '<div />' } }] })

async function offline() {
  const auth = useAuthStore()
  vi.mocked(authService.me).mockRejectedValue({ code: 'ERR_NETWORK' })
  await auth.fetchCurrentUser()

  return auth
}

describe('ReconnectScreen', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout'] })
    setActivePinia(createPinia())
    localStorage.clear()
    localStorage.setItem('auth_token', 'saved-token')
    vi.mocked(authService.me).mockReset()
    vi.mocked(authService.logout).mockReset()
  })

  it('says what is wrong and offers a retry, and shows no account data', async () => {
    const auth = useAuthStore()
    vi.mocked(authService.me).mockRejectedValue({ code: 'ERR_NETWORK' })
    const fetching = auth.fetchCurrentUser()
    await vi.runAllTimersAsync()
    await fetching

    const wrapper = mount(ReconnectScreen, { global: { plugins: [router()] } })

    expect(wrapper.get('[data-testid="reconnect"]').attributes('role')).toBe('alert')
    expect(wrapper.get('[data-testid="reconnect-reason"]').text()).toContain('offline')
    expect(wrapper.text()).not.toContain('alonso')
    expect(wrapper.get('[data-testid="reconnect-retry"]').text()).toBe('Try again')
    expect(wrapper.get('[data-testid="reconnect-retry"]').classes()).toContain('min-h-11')
  })

  it('names each kind of failure', async () => {
    const auth = useAuthStore()
    const cases: [object, string][] = [
      [{ code: 'ECONNABORTED' }, 'took too long'],
      [{ response: { status: 503, headers: {} } }, 'had a problem'],
      [{ response: { status: 429, headers: {} } }, 'Too many requests'],
    ]

    for (const [error, words] of cases) {
      vi.mocked(authService.me).mockRejectedValue(error)
      const fetching = auth.fetchCurrentUser()
      await vi.runAllTimersAsync()
      await fetching
      const wrapper = mount(ReconnectScreen, { global: { plugins: [router()] } })
      expect(wrapper.get('[data-testid="reconnect-reason"]').text()).toContain(words)
    }
  })

  it('retrying brings the app back when the server answers', async () => {
    const fetching = offline()
    await vi.runAllTimersAsync()
    const auth = await fetching
    const wrapper = mount(ReconnectScreen, { global: { plugins: [router()] } })
    vi.mocked(authService.me).mockResolvedValue(makeUser())

    await wrapper.get('[data-testid="reconnect-retry"]').trigger('click')
    await flushPromises()

    expect(auth.isVerified).toBe(true)
    expect(localStorage.getItem('auth_token')).toBe('saved-token')
  })

  it('signing out forgets the token on this device even though the server is unreachable', async () => {
    const fetching = offline()
    await vi.runAllTimersAsync()
    const auth = await fetching
    vi.mocked(authService.logout).mockRejectedValue({ code: 'ERR_NETWORK' })
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const wrapper = mount(ReconnectScreen, { global: { plugins: [router()] } })

    await wrapper.get('[data-testid="reconnect-signout"]').trigger('click')
    await flushPromises()

    expect(auth.sessionState).toBe('signed_out')
    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(assign).toHaveBeenCalled()
    vi.unstubAllGlobals()
  })
})
