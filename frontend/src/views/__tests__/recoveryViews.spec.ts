import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'

import { applyLocale } from '@/i18n'
import * as authService from '@/services/auth'
import ForgotPasswordView from '@/views/ForgotPasswordView.vue'
import ResetPasswordView from '@/views/ResetPasswordView.vue'

vi.mock('@/services/auth', () => ({ forgotPassword: vi.fn(), resetPassword: vi.fn(), register: vi.fn(), login: vi.fn(), logout: vi.fn(), me: vi.fn(), updateLocale: vi.fn() }))

const router = () =>
  createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'dashboard', component: { template: '<div />' } },
      { path: '/login', name: 'login', component: { template: '<div />' } },
      { path: '/forgot-password', name: 'forgot-password', component: { template: '<div />' } },
    ],
  })

describe('ForgotPasswordView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('shows exactly what the server said, which is the same for every address', async () => {
    vi.mocked(authService.forgotPassword).mockResolvedValue({ message: 'If an account exists for that email, a reset link is on its way.' })
    const wrapper = mount(ForgotPasswordView, { global: { plugins: [router()] } })

    await wrapper.get('#email').setValue('anyone@example.com')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(authService.forgotPassword).toHaveBeenCalledWith('anyone@example.com')
    expect(wrapper.get('[data-testid="forgot-sent"]').text()).toContain('If an account exists')
    expect(wrapper.find('form').exists()).toBe(false)
  })

  it('says plainly when recovery is not available, and keeps the form', async () => {
    vi.mocked(authService.forgotPassword).mockRejectedValue({ response: { status: 503, data: { message: 'Password recovery is not available yet.' } } })
    const wrapper = mount(ForgotPasswordView, { global: { plugins: [router()] } })

    await wrapper.get('#email').setValue('a@example.com')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toBe('Password recovery is not available yet.')
    expect(wrapper.find('[data-testid="forgot-sent"]').exists()).toBe(false)
    expect(wrapper.find('form').exists()).toBe(true)
  })

  it('has a fallback when the server cannot be reached, in the language on screen', async () => {
    vi.mocked(authService.forgotPassword).mockRejectedValue(new Error('Network Error'))
    const wrapper = mount(ForgotPasswordView, { global: { plugins: [router()] } })

    await wrapper.get('#email').setValue('a@example.com')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe("Couldn't send the reset link. Please try again.")

    applyLocale('es')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('No se pudo enviar el enlace. Inténtalo de nuevo.')
  })

  it('has 44px controls and a back link', () => {
    const wrapper = mount(ForgotPasswordView, { global: { plugins: [router()] } })

    expect(wrapper.get('button[type="submit"]').classes()).toContain('min-h-11')
    expect(wrapper.get('a[href="/login"]').classes()).toContain('min-h-11')
  })
})

describe('ResetPasswordView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    localStorage.setItem('auth_token', 'old')
  })

  function open(hash: string) {
    window.history.replaceState(null, '', `/reset-password${hash}`)

    return mount(ResetPasswordView, { global: { plugins: [router()] } })
  }

  it('reads the token from the fragment, then removes it from the address bar', async () => {
    const wrapper = open('#token=abc123&email=ana%40example.com')
    await flushPromises()

    expect(window.location.hash).toBe('')
    expect(window.location.href).not.toContain('abc123')
    expect(wrapper.find('form').exists()).toBe(true)

    vi.mocked(authService.resetPassword).mockResolvedValue({ message: 'Your password has been changed.' })
    await wrapper.get('#password').setValue('a-new-password')
    await wrapper.get('#confirmation').setValue('a-new-password')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(authService.resetPassword).toHaveBeenCalledWith({ email: 'ana@example.com', token: 'abc123', password: 'a-new-password', password_confirmation: 'a-new-password' })
    expect(wrapper.get('[data-testid="reset-done"]').text()).toContain('Your password has been changed.')
    // Every session was ended by the server; this device forgets its token too.
    expect(localStorage.getItem('auth_token')).toBeNull()
  })

  it('asks for a new link when the link is incomplete', async () => {
    const wrapper = open('')
    await flushPromises()

    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.get('[data-testid="reset-missing"]').text()).toContain('incomplete')
  })

  it('shows the server\'s refusal for a used or expired link and offers a new one', async () => {
    const wrapper = open('#token=old&email=ana%40example.com')
    await flushPromises()
    vi.mocked(authService.resetPassword).mockRejectedValue({ response: { status: 422, data: { message: 'This reset link is invalid or has expired. Request a new one.' } } })

    await wrapper.get('#password').setValue('a-new-password')
    await wrapper.get('#confirmation').setValue('a-new-password')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain('invalid or has expired')
    expect(wrapper.find('a[href="/forgot-password"]').exists()).toBe(true)
    expect(localStorage.getItem('auth_token')).toBe('old')
  })
})
