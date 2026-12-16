import type { User } from '@/types'

/** A signed-in adult whose account is complete: AI open, nothing to accept, setup done, removal and deletion as configured. */
export function makeUser(overrides: Partial<User> = {}): User {
  return {
    id: 1,
    name: 'Alonso',
    email: 'alonso@example.com',
    timezone: null,
    locale: 'en',
    ai_access: { allowed: true, reason: 'allowed' },
    age_confirmation_available: false,
    pending_documents: [],
    onboarding: { status: 'completed', step: 0 },
    features: { voiding: true, account_deletion: false },
    ...overrides,
  }
}

/** The body a valid sign-up sends, for tests that only care about something else. */
export const adultRegistration = {
  adult_confirmation: true,
  birth_year: new Date().getFullYear() - 30,
  accepted_documents: { terms: 'v1', privacy: 'v1', ai_notice: 'v1' },
}

/** Fills the adult confirmation, the year and the notices on the sign-up form (after the notices have loaded). */
export async function completeSignUp(wrapper: { get: (selector: string) => { setValue: (value: unknown) => Promise<void> } }) {
  await wrapper.get('#birth_year').setValue(new Date().getFullYear() - 30)
  await wrapper.get('[data-testid="register-adult"]').setValue(true)
  await wrapper.get('[data-testid="register-notices"]').setValue(true)
}
