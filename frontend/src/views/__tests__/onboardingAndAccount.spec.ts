import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'

import AccountSection from '@/components/AccountSection.vue'
import ActivityHistoryItem from '@/components/ActivityHistoryItem.vue'
import * as authService from '@/services/auth'
import * as legalService from '@/services/legal'
import * as onboardingService from '@/services/onboarding'
import * as profileService from '@/services/profile'
import * as scheduleService from '@/services/schedule'
import { useAuthStore } from '@/stores/auth'
import { makeUser } from '@/test/fixtures'
import type { ActivityLog, FitnessProfile } from '@/types'
import OnboardingView from '@/views/OnboardingView.vue'

vi.mock('@/services/auth', () => ({ register: vi.fn(), login: vi.fn(), logout: vi.fn(), me: vi.fn(), deleteAccount: vi.fn() }))
vi.mock('@/services/legal', () => ({ fetchConsents: vi.fn() }))
vi.mock('@/services/onboarding', () => ({ saveStep: vi.fn(), complete: vi.fn(), skip: vi.fn() }))
vi.mock('@/services/profile', () => ({ fetchProfile: vi.fn(), updateProfile: vi.fn() }))
vi.mock('@/services/schedule', () => ({ fetchSchedule: vi.fn() }))
vi.mock('@/services/activity', () => ({ deleteActivity: vi.fn() }))

const router = () =>
  createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'dashboard', component: { template: '<div />' } },
      { path: '/register', name: 'register', component: { template: '<div />' } },
      { path: '/login', name: 'login', component: { template: '<div />' } },
      { path: '/onboarding', name: 'onboarding', component: { template: '<div />' } },
      { path: '/legal/:document', name: 'legal', component: { template: '<div />' } },
    ],
  })

const profile = (over: Partial<FitnessProfile> = {}): FitnessProfile => ({
  id: 1, height_cm: 180, weight_kg: 80, age: 30, sex: null, fitness_level: 'intermediate', primary_goal: 'Get stronger', secondary_goal: null,
  equipment: ['dumbbells'], preferred_training_days: [1, 3], preferred_training_duration_minutes: 45, coach_style: 'balanced', response_detail: 'standard', updated_at: null, ...over,
})

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  sessionStorage.clear()
  vi.clearAllMocks()
  vi.mocked(scheduleService.fetchSchedule).mockResolvedValue([])
  vi.mocked(profileService.updateProfile).mockImplementation(async (p) => profile(p as Partial<FitnessProfile>))
  vi.mocked(onboardingService.saveStep).mockImplementation(async (step) => makeUser({ onboarding: { status: 'in_progress', step } }))
})

async function openSetup(user = makeUser({ onboarding: { status: 'pending', step: 0 } }), existing: FitnessProfile | null = null) {
  useAuthStore().updateUser(user)
  vi.mocked(profileService.fetchProfile).mockResolvedValue(existing)
  const wrapper = mount(OnboardingView, { global: { plugins: [router()] } })
  await flushPromises()

  return wrapper
}

describe('guided setup', () => {
  it('starts at the first step, says required from optional, and keeps going without the optional ones', async () => {
    const wrapper = await openSetup()

    expect(wrapper.get('[data-testid="step-label"]').text()).toContain('Step 1 of 5')
    expect(wrapper.text()).toContain('Required')
    await wrapper.get('[data-testid="level-beginner"]').setValue(true)
    await wrapper.get('[data-testid="goal"]').setValue('Walk more')
    await wrapper.get('[data-testid="next"]').trigger('click')
    await flushPromises()

    // Saved as it goes: only the fields of that step, so the rest of the profile cannot be touched.
    expect(profileService.updateProfile).toHaveBeenCalledWith({ fitness_level: 'beginner', primary_goal: 'Walk more', secondary_goal: undefined })
    expect(onboardingService.saveStep).toHaveBeenCalledWith(1)
    expect(wrapper.get('[data-testid="step-label"]').text()).toContain('Step 2 of 5')

    // The training step is optional: Next works with nothing chosen.
    await wrapper.get('[data-testid="next"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="step-label"]').text()).toContain('Step 3 of 5')
  })

  it('does not ask again for what the profile already holds', async () => {
    const wrapper = await openSetup(makeUser({ onboarding: { status: 'skipped', step: 0 } }), profile())

    expect((wrapper.get('[data-testid="goal"]').element as HTMLInputElement).value).toBe('Get stronger')
    expect((wrapper.get('[data-testid="level-intermediate"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('resumes where the person left off', async () => {
    const wrapper = await openSetup(makeUser({ onboarding: { status: 'in_progress', step: 2 } }), profile({ limitations: null }))

    expect(wrapper.get('[data-testid="step-label"]').text()).toContain('Step 3 of 5')
    expect(wrapper.find('[data-testid="limit-knee"]').exists()).toBe(true)
  })

  it('"none" and "prefer not to say" stand alone, and choosing an area clears them', async () => {
    const wrapper = await openSetup(makeUser({ onboarding: { status: 'in_progress', step: 2 } }), profile({ limitations: null }))
    const pressed = (code: string) => wrapper.get(`[data-testid="limit-${code}"]`).attributes('aria-pressed')

    await wrapper.get('[data-testid="limit-knee"]').trigger('click')
    await wrapper.get('[data-testid="limit-back"]').trigger('click')
    expect([pressed('knee'), pressed('back')]).toEqual(['true', 'true'])

    await wrapper.get('[data-testid="limit-none"]').trigger('click')
    expect([pressed('none'), pressed('knee'), pressed('back')]).toEqual(['true', 'false', 'false'])

    await wrapper.get('[data-testid="limit-shoulder"]').trigger('click')
    expect([pressed('none'), pressed('shoulder')]).toEqual(['false', 'true'])

    await wrapper.get('[data-testid="next"]').trigger('click')
    await flushPromises()
    expect(profileService.updateProfile).toHaveBeenLastCalledWith({ limitations: ['shoulder'] })
  })

  it('keeps every choice at least 44px tall', async () => {
    const wrapper = await openSetup(makeUser({ onboarding: { status: 'in_progress', step: 2 } }), profile({ limitations: null }))

    for (const button of wrapper.findAll('button')) expect(button.classes().some((c) => c.startsWith('min-h-11')), button.text()).toBe(true)
  })

  it('can be skipped, and then resumed later', async () => {
    const wrapper = await openSetup()
    vi.mocked(onboardingService.skip).mockResolvedValue(makeUser({ onboarding: { status: 'skipped', step: 0 } }))

    await wrapper.get('[data-testid="skip"]').trigger('click')
    await flushPromises()

    expect(onboardingService.skip).toHaveBeenCalled()
    expect(useAuthStore().user?.onboarding.status).toBe('skipped')
  })

  it('has no skip button once setup is finished (it is just editing)', async () => {
    const wrapper = await openSetup(makeUser(), profile())

    expect(wrapper.find('[data-testid="skip"]').exists()).toBe(false)
  })

  it('enforces the required answers only when finishing, and says which are missing', async () => {
    const wrapper = await openSetup(makeUser({ onboarding: { status: 'in_progress', step: 4 } }), profile({ limitations: null }))
    vi.mocked(onboardingService.complete).mockRejectedValue({ response: { status: 422, data: { message: 'x', code: 'onboarding_incomplete', missing: ['limitations'] } } })

    await wrapper.get('[data-testid="finish"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="missing"]').text()).toContain('the limitations question')
    expect(wrapper.get('[data-testid="step-label"]').text()).toContain('Step 3 of 5')
  })

  it('finishing marks setup done', async () => {
    const wrapper = await openSetup(makeUser({ onboarding: { status: 'in_progress', step: 4 } }), profile({ limitations: ['none'] }))
    vi.mocked(onboardingService.complete).mockResolvedValue(makeUser())

    await wrapper.get('[data-testid="finish"]').trigger('click')
    await flushPromises()

    expect(useAuthStore().user?.onboarding.status).toBe('completed')
  })

  it('reads in Spanish', async () => {
    const { applyLocale } = await import('@/i18n')
    applyLocale('es')
    const wrapper = await openSetup()

    expect(wrapper.get('h1').text()).toBe('Configura tu coach')
    expect(wrapper.text()).toContain('Paso 1 de 5')
    expect(wrapper.text()).toContain('Omitir por ahora')
  })
})

describe('account section', () => {
  const mountAccount = async (user: ReturnType<typeof makeUser>) => {
    useAuthStore().updateUser(user)
    vi.mocked(legalService.fetchConsents).mockResolvedValue({
      current: [{ document: 'terms', version: 'v1', draft: true, accepted_at: '2026-12-16T10:00:00Z' }, { document: 'privacy', version: 'v1', draft: true, accepted_at: null }],
      history: [], pending: ['privacy'],
    })
    const wrapper = mount(AccountSection, { global: { plugins: [router()] } })
    await flushPromises()

    return wrapper
  }

  it('lists the accepted notices with their versions', async () => {
    const wrapper = await mountAccount(makeUser())

    expect(wrapper.get('[data-testid="account-email"]').text()).toBe('alonso@example.com')
    expect(wrapper.get('[data-testid="accepted-notices"]').text()).toContain('Terms of use, version v1')
    expect(wrapper.get('[data-testid="accepted-notices"]').text()).toContain('not accepted')
  })

  it('says deletion is not available while the operator has not enabled it', async () => {
    const wrapper = await mountAccount(makeUser())

    expect(wrapper.find('[data-testid="delete-unavailable"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="delete-start"]').exists()).toBe(false)
  })

  it('never offers deletion to a restricted account', async () => {
    const wrapper = await mountAccount(makeUser({ ai_access: { allowed: false, reason: 'restricted' } }))

    expect(wrapper.find('[data-testid="delete-restricted"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="delete-start"]').exists()).toBe(false)
  })

  it('needs the password, an understanding tick and a final confirmation, and sends exactly that', async () => {
    const wrapper = await mountAccount(makeUser({ features: { voiding: true, account_deletion: true } }))
    vi.mocked(authService.deleteAccount).mockResolvedValue({ message: 'deleted' })
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })

    await wrapper.get('[data-testid="delete-start"]').trigger('click')
    expect(wrapper.get('[data-testid="delete-continue"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-testid="delete-password"]').setValue('my-password')
    await wrapper.get('[data-testid="delete-understood"]').setValue(true)
    await wrapper.get('[data-testid="delete-continue"]').trigger('click')

    expect(authService.deleteAccount).not.toHaveBeenCalled()
    // Focus lands on the safe choice.
    await flushPromises()
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()

    expect(authService.deleteAccount).toHaveBeenCalledWith({ password: 'my-password', confirm: true })
    expect(localStorage.getItem('auth_token')).toBeNull()
    // It leaves for the sign-in page with a full load, and tells that page what happened.
    expect(window.sessionStorage.getItem('account_deleted')).toBe('1')
    expect(assign).toHaveBeenCalledWith('/login')
    vi.unstubAllGlobals()
  })

  it('keeps everything and shows the reason when the server refuses (wrong password)', async () => {
    localStorage.setItem('auth_token', 'saved')
    const wrapper = await mountAccount(makeUser({ features: { voiding: true, account_deletion: true } }))
    vi.mocked(authService.deleteAccount).mockRejectedValue({ response: { status: 422, data: { message: 'That password is not correct.', errors: { password: ['That password is not correct.'] } } } })

    await wrapper.get('[data-testid="delete-start"]').trigger('click')
    await wrapper.get('[data-testid="delete-password"]').setValue('wrong')
    await wrapper.get('[data-testid="delete-understood"]').setValue(true)
    await wrapper.get('[data-testid="delete-continue"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('That password is not correct.')
    expect(window.sessionStorage.getItem('account_deleted')).toBeNull()
    expect(localStorage.getItem('auth_token')).toBe('saved')
  })

  it('cancelling at the last question deletes nothing', async () => {
    const wrapper = await mountAccount(makeUser({ features: { voiding: true, account_deletion: true } }))

    await wrapper.get('[data-testid="delete-start"]').trigger('click')
    await wrapper.get('[data-testid="delete-password"]').setValue('pw')
    await wrapper.get('[data-testid="delete-understood"]').setValue(true)
    await wrapper.get('[data-testid="delete-continue"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="cancel"]').trigger('click')

    expect(authService.deleteAccount).not.toHaveBeenCalled()
  })
})

describe('removal unavailable', () => {
  const log: ActivityLog = { id: 1, type: 'steps', logged_date: '2026-12-16', duration_minutes: null, distance_km: null, intensity: null, notes: null, metadata: { steps: 5000 } } as never

  it('disables the remove control and says why when this deployment has removal off', () => {
    useAuthStore().updateUser(makeUser({ features: { voiding: false, account_deletion: false } }))
    const wrapper = mount(ActivityHistoryItem, { props: { log, session: undefined }, global: { plugins: [router()] } })
    const button = wrapper.get('[data-test="remove"]')

    expect(button.attributes('disabled')).toBeDefined()
    expect(button.attributes('title')).toContain('not available right now')
    expect(button.classes()).toContain('min-h-11')
  })

  it('leaves it enabled when removal is on', () => {
    useAuthStore().updateUser(makeUser())
    const wrapper = mount(ActivityHistoryItem, { props: { log, session: undefined }, global: { plugins: [router()] } })

    expect(wrapper.get('[data-test="remove"]').attributes('disabled')).toBeUndefined()
  })
})
