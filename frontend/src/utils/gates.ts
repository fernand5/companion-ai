import type { User } from '@/types'

/** Routes a signed-in person may always reach, whatever is still to be accepted or set up. */
const ALWAYS = ['legal', 'notices']

/**
 * Where a signed-in account must go first, if anywhere: new or changed notices come before everything, then the guided
 * setup for an account that has not started it. Skipped and finished setups never redirect, and neither does an account
 * that existed before setup did (its status is `completed`).
 */
export function requiredGate(user: User | null, routeName: unknown): 'notices' | 'onboarding' | null {
  if (!user) return null

  const name = typeof routeName === 'string' ? routeName : ''

  if (user.pending_documents.length > 0 && !ALWAYS.includes(name)) return 'notices'

  if (user.onboarding.status === 'pending' && ![...ALWAYS, 'onboarding'].includes(name)) return 'onboarding'

  return null
}
