import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import ActivityHistoryItem from '@/components/ActivityHistoryItem.vue'
import UnlistedWorkouts from '@/components/UnlistedWorkouts.vue'
import WorkoutLogForm from '@/components/WorkoutLogForm.vue'
import * as activityService from '@/services/activity'
import * as workoutService from '@/services/workouts'
import { useActivityStore } from '@/stores/activity'
import type { ActivityLog, WorkoutSession } from '@/types'

vi.mock('@/services/activity')
vi.mock('@/services/weight')
vi.mock('@/services/workouts')

const entry = { id: 9, type: 'weight', logged_date: '2026-12-01', metadata: { weight_kg: 180 }, workout_session_id: null } as unknown as ActivityLog

describe('removing and correcting what was recorded', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    vi.mocked(activityService.fetchActivity).mockResolvedValue([])
    vi.mocked(workoutService.fetchWorkouts).mockResolvedValue([])
    vi.mocked(workoutService.fetchUnlistedWorkouts).mockResolvedValue([])
  })

  it('asks before removing, and cancelling removes nothing', async () => {
    const wrapper = mount(ActivityHistoryItem, { props: { log: entry } })

    await wrapper.find('[data-test="remove"]').trigger('click')
    expect(activityService.deleteActivity).not.toHaveBeenCalled()
    await wrapper.find('[data-test="cancel"]').trigger('click')
    expect(wrapper.find('[data-test="confirm-remove"]').exists()).toBe(false)

    await wrapper.find('[data-test="remove"]').trigger('click')
    await wrapper.find('[data-test="confirm-remove"]').trigger('click')
    await flushPromises()

    expect(activityService.deleteActivity).toHaveBeenCalledWith(9)
    expect(activityService.fetchActivity).toHaveBeenCalled()
  })

  it('says so when a removal fails and keeps the entry', async () => {
    vi.mocked(activityService.deleteActivity).mockRejectedValue(new Error('offline'))
    useActivityStore().logs = [entry]
    const wrapper = mount(ActivityHistoryItem, { props: { log: entry } })

    await wrapper.find('[data-test="remove"]').trigger('click')
    await wrapper.find('[data-test="confirm-remove"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').exists()).toBe(true)
    expect(useActivityStore().logs).toHaveLength(1)
  })

  it('sends a corrected weight with its date', async () => {
    const wrapper = mount(ActivityHistoryItem, { props: { log: entry } })

    await wrapper.find('[data-test="correct"]').trigger('click')
    await wrapper.find('input[type="number"]').setValue('80.5')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(activityService.updateActivity).toHaveBeenCalledWith(9, { logged_date: '2026-12-01', metadata: { weight_kg: 80.5 } })
  })

  it('offers the unlisted workouts for review and acts only on the choice made', async () => {
    const session = { id: 4, logged_date: '2026-11-30', exercises: [] } as unknown as WorkoutSession
    const wrapper = mount(UnlistedWorkouts)
    expect(wrapper.find('section').exists()).toBe(false)

    useActivityStore().unlisted = [session]
    await flushPromises()
    expect(workoutService.deleteWorkout).not.toHaveBeenCalled()

    await wrapper.find('[data-test="remove"]').trigger('click')
    expect(workoutService.deleteWorkout).not.toHaveBeenCalled()
    await wrapper.find('[data-test="confirm-remove"]').trigger('click')
    await flushPromises()

    expect(workoutService.deleteWorkout).toHaveBeenCalledWith(4)
    expect(workoutService.listWorkoutAgain).not.toHaveBeenCalled()
  })

  it('retries a failed save with the same id and gives the next save a new one', async () => {
    vi.mocked(workoutService.logWorkout).mockRejectedValueOnce(new Error('response lost')).mockResolvedValue({ id: 1 } as WorkoutSession)
    const wrapper = mount(WorkoutLogForm)
    await wrapper.find('input').setValue('Squat')

    for (let i = 0; i < 2; i++) {
      await wrapper.find('form').trigger('submit')
      await flushPromises()
    }
    await wrapper.find('input').setValue('Squat')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const ids = vi.mocked(workoutService.logWorkout).mock.calls.map(([payload]) => payload.client_request_id)
    expect(ids[0]).toMatch(/^[0-9a-f-]{36}$/)
    expect(ids[1]).toBe(ids[0])
    expect(ids[2]).not.toBe(ids[0])
  })
})
