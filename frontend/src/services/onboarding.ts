import api from '@/services/api'
import type { User } from '@/types'

/** Where the person is in setup. The answers themselves are saved through the profile endpoint as they go. */
export function saveStep(step: number) {
  return api.post<User>('/onboarding/progress', { step }).then((r) => r.data)
}

export function complete() {
  return api.post<User>('/onboarding/complete').then((r) => r.data)
}

export function skip() {
  return api.post<User>('/onboarding/skip').then((r) => r.data)
}
