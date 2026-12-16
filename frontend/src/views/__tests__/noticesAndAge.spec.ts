import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'

import AiAccessNotice from '@/components/AiAccessNotice.vue'
import * as authService from '@/services/auth'
import * as legalService from '@/services/legal'
import { useAuthStore } from '@/stores/auth'
import { completeSignUp, makeUser } from '@/test/fixtures'
import { requiredGate } from '@/utils/gates'
import NoticesView from '@/views/NoticesView.vue'
import RegisterView from '@/views/RegisterView.vue'

vi.mock('@/services/auth', () => ({ register: vi.fn(), login: vi.fn(), logout: vi.fn(), me: vi.fn(), confirmAge: vi.fn() }))
vi.mock('@/services/legal', () => ({
  fetchLegalIndex: vi.fn(),
  acceptDocuments: vi.fn(),
  fetchConsents: vi.fn(),
}))

const docs = [
  { document: 'terms', version: 'v2', draft: true, required_at_registration: true },
  { document: 'privacy', version: 'v2', draft: true, required_at_registration: true },
  { document: 'ai_notice', version: 'v2', draft: false, required_at_registration: true },
] as const

const router = () =>
  createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'dashboard', component: { template: '<div />' } },
      { path: '/login', name: 'login', component: { template: '<div />' } },
      { path: '/notices', name: 'notices', component: { template: '<div />' } },
      { path: '/legal/:document', name: 'legal', component: { template: '<div />' } },
    ],
  })

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(legalService.fetchLegalIndex).mockResolvedValue([...docs] as never)
})

describe('registration needs the adult confirmation, the year and the notices', () => {
  it('keeps Register closed until all three are given, and sends the versions that were shown', async () => {
    vi.mocked(authService.register).mockResolvedValue({ user: makeUser(), token: 't' })
    const wrapper = mount(RegisterView, { global: { plugins: [router()] } })
    await flushPromises()
    await wrapper.get('#name').setValue('Ana')
    await wrapper.get('#email').setValue('ana@example.com')
    await wrapper.get('#password').setValue('password123')
    await wrapper.get('#password_confirmation').setValue('password123')

    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await wrapper.get('form').trigger('submit')
    expect(authService.register).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="register-adult"]').setValue(true)
    await wrapper.get('#birth_year').setValue(new Date().getFullYear() - 30)
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="register-notices"]').setValue(true)
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(authService.register).toHaveBeenCalledWith(
      expect.objectContaining({ adult_confirmation: true, birth_year: new Date().getFullYear() - 30, accepted_documents: { terms: 'v2', privacy: 'v2', ai_notice: 'v2' } }),
    )
  })

  it('links to each notice and says they are drafts', async () => {
    const wrapper = mount(RegisterView, { global: { plugins: [router()] } })
    await flushPromises()

    for (const doc of ['terms', 'privacy', 'ai_notice']) {
      expect(wrapper.find(`a[href="/legal/${doc}"]`).exists()).toBe(true)
    }
    expect(wrapper.text()).toContain('drafts awaiting review')
  })

  it('cannot be submitted when the notices could not be loaded, and says why', async () => {
    vi.mocked(legalService.fetchLegalIndex).mockRejectedValue(new Error('Network Error'))
    const wrapper = mount(RegisterView, { global: { plugins: [router()] } })
    await flushPromises()
    await completeSignUp(wrapper)

    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('Could not load the notices')
  })

  it('does not offer a birth year that makes the person younger than 18', async () => {
    const wrapper = mount(RegisterView, { global: { plugins: [router()] } })

    expect(wrapper.get('#birth_year').attributes('max')).toBe(String(new Date().getFullYear() - 18))
  })
})

describe('where an account must go first', () => {
  it('sends new or changed notices before anything else, and setup after them', () => {
    const pending = makeUser({ pending_documents: ['privacy'] })

    expect(requiredGate(pending, 'dashboard')).toBe('notices')
    expect(requiredGate(pending, 'notices')).toBeNull()
    expect(requiredGate(pending, 'legal')).toBeNull()
    expect(requiredGate(makeUser({ onboarding: { status: 'pending', step: 0 } }), 'dashboard')).toBe('onboarding')
    expect(requiredGate(makeUser({ onboarding: { status: 'pending', step: 0 } }), 'onboarding')).toBeNull()
    expect(requiredGate(makeUser({ pending_documents: ['terms'], onboarding: { status: 'pending', step: 0 } }), 'onboarding')).toBe('notices')
  })

  it('never redirects an account that finished, skipped or predates setup', () => {
    for (const status of ['completed', 'skipped', 'in_progress'] as const) {
      expect(requiredGate(makeUser({ onboarding: { status, step: 2 } }), 'dashboard')).toBeNull()
    }
    expect(requiredGate(null, 'dashboard')).toBeNull()
  })
})

describe('NoticesView', () => {
  it('lists only what is pending and accepts the versions the server lists', async () => {
    const auth = useAuthStore()
    auth.updateUser(makeUser({ pending_documents: ['privacy', 'ai_notice'] }))
    vi.mocked(legalService.acceptDocuments).mockResolvedValue({ current: [], history: [], pending: [] })
    vi.mocked(authService.me).mockResolvedValue(makeUser())
    const r = router()
    const wrapper = mount(NoticesView, { global: { plugins: [r] } })
    await flushPromises()

    expect(wrapper.findAll('[data-testid="pending-notices"] li')).toHaveLength(2)
    expect(wrapper.get('[data-testid="notices-submit"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="notices-agree"]').setValue(true)
    await wrapper.get('[data-testid="notices-submit"]').trigger('click')
    await flushPromises()

    expect(legalService.acceptDocuments).toHaveBeenCalledWith({ privacy: 'v2', ai_notice: 'v2' })
    expect(auth.user?.pending_documents).toEqual([])
  })
})

describe('AiAccessNotice', () => {
  const mountFor = (user: ReturnType<typeof makeUser>) => {
    useAuthStore().updateUser(user)

    return mount(AiAccessNotice, { global: { plugins: [router()] } })
  }

  it('shows nothing when the coach is open', () => {
    expect(mountFor(makeUser()).find('[data-testid="ai-access-notice"]').exists()).toBe(false)
  })

  it('explains a restricted account and offers no way around it', () => {
    const wrapper = mountFor(makeUser({ ai_access: { allowed: false, reason: 'restricted' }, age_confirmation_available: true }))

    expect(wrapper.get('[data-testid="ai-access-notice"]').text()).toContain('not available for this account')
    expect(wrapper.find('[data-testid="age-adult"]').exists()).toBe(false)
  })

  it('tells an unconfirmed account to ask the operator when self-confirmation is off', () => {
    const wrapper = mountFor(makeUser({ ai_access: { allowed: false, reason: 'age_unconfirmed' }, age_confirmation_available: false }))

    expect(wrapper.text()).toContain('18 or older')
    expect(wrapper.text()).toContain('Ask the person who runs this service')
    expect(wrapper.find('[data-testid="age-adult"]').exists()).toBe(false)
  })

  it('lets an unconfirmed account confirm itself only when the server allows it, and updates the account', async () => {
    const wrapper = mountFor(makeUser({ ai_access: { allowed: false, reason: 'age_unconfirmed' }, age_confirmation_available: true }))
    vi.mocked(authService.confirmAge).mockResolvedValue(makeUser())

    expect(wrapper.get('[data-testid="age-submit"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-testid="age-adult"]').setValue(true)
    await wrapper.get('[data-testid="age-year"]').setValue(1990)
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(authService.confirmAge).toHaveBeenCalledWith({ adult_confirmation: true, birth_year: 1990 })
    expect(useAuthStore().user?.ai_access.allowed).toBe(true)
  })

  it('points a new notice to the notices page', () => {
    const wrapper = mountFor(makeUser({ ai_access: { allowed: false, reason: 'notice_not_accepted' } }))

    expect(wrapper.text()).toContain('Accept the current notices')
  })
})
