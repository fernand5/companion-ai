import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import ActivityQuickLogForm from '@/components/ActivityQuickLogForm.vue'
import WeightLogForm from '@/components/WeightLogForm.vue'
import WorkoutLogForm from '@/components/WorkoutLogForm.vue'
import * as activityService from '@/services/activity'
import * as weightService from '@/services/weight'
import * as workoutService from '@/services/workouts'
import { useActivityStore } from '@/stores/activity'
import type { ActivityLog, WorkoutSession } from '@/types'

vi.mock('@/services/activity')
vi.mock('@/services/weight')
vi.mock('@/services/workouts')

const session = { id: 5 } as WorkoutSession
const log = { id: 9, type: 'strength', workout_session_id: 5 } as ActivityLog

/** A save that stays on its way until the test lets it finish. */
function pending<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason: Error) => void
  const promise = new Promise<T>((done, fail) => {
    resolve = done
    reject = fail
  })

  return { promise, resolve, reject }
}

describe('saving from the Activity forms', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    vi.mocked(activityService.fetchActivity).mockResolvedValue([log])
    vi.mocked(workoutService.fetchWorkouts).mockResolvedValue([session])
  })

  it('sends one workout however often it is submitted while the first is on its way', async () => {
    const save = pending<WorkoutSession>()
    vi.mocked(workoutService.logWorkout).mockReturnValue(save.promise)
    const wrapper = mount(WorkoutLogForm)

    await wrapper.find('form').trigger('submit')
    await wrapper.find('form').trigger('submit')

    expect(workoutService.logWorkout).toHaveBeenCalledTimes(1)
    expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined()

    save.resolve(session)
    await flushPromises()

    expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined()
  })

  it('keeps what was typed and says so when a save fails, with nothing added to History', async () => {
    vi.mocked(workoutService.logWorkout).mockRejectedValue(new Error('offline'))
    const wrapper = mount(WorkoutLogForm)
    const name = wrapper.find('input')
    await name.setValue('Squat')

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect((name.element as HTMLInputElement).value).toBe('Squat')
    expect(wrapper.find('[role="alert"]').exists()).toBe(true)
    expect(useActivityStore().logs).toEqual([])
  })

  it('does not call a saved workout failed when only reading History back fails', async () => {
    vi.mocked(workoutService.logWorkout).mockResolvedValue(session)
    vi.mocked(activityService.fetchActivity).mockRejectedValue(new Error('offline'))
    const wrapper = mount(WorkoutLogForm)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(useActivityStore().error).not.toBeNull()
  })

  it('records a quick entry once on a double submit', async () => {
    const save = pending<ActivityLog>()
    vi.mocked(activityService.logActivity).mockReturnValue(save.promise)
    const wrapper = mount(ActivityQuickLogForm)

    await wrapper.find('form').trigger('submit')
    await wrapper.find('form').trigger('submit')

    expect(activityService.logActivity).toHaveBeenCalledTimes(1)
  })

  it('records a weight once on a double submit and reports a failure', async () => {
    const save = pending<ActivityLog>()
    vi.mocked(weightService.logWeight).mockReturnValue(save.promise)
    const wrapper = mount(WeightLogForm)
    await wrapper.find('input').setValue('80')

    await wrapper.find('form').trigger('submit')
    await wrapper.find('form').trigger('submit')
    expect(weightService.logWeight).toHaveBeenCalledTimes(1)

    save.reject(new Error('offline'))
    await flushPromises()

    expect(wrapper.find('[role="alert"]').exists()).toBe(true)
    expect(wrapper.emitted('logged')).toBeUndefined()
  })
})
