import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import * as activityService from '@/services/activity'
import * as workoutService from '@/services/workouts'
import { useActivityStore } from '@/stores/activity'
import type { ActivityLog, WorkoutSession } from '@/types'

vi.mock('@/services/activity')
vi.mock('@/services/workouts')

describe('a saved workout appears in History at once (BUG-026)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
  })

  it('shows the new entry without a reload', async () => {
    const session = { id: 5 } as WorkoutSession
    const log = { id: 9, type: 'strength', workout_session_id: 5 } as ActivityLog
    vi.mocked(workoutService.logWorkout).mockResolvedValue(session)
    vi.mocked(workoutService.fetchWorkouts).mockResolvedValue([session])
    vi.mocked(activityService.fetchActivity).mockResolvedValue([log])

    const store = useActivityStore()
    await store.logWorkout({ exercises: [] })

    expect(store.logs).toEqual([log])
  })
})
