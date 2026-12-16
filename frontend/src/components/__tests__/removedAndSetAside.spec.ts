import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import ConfirmAction from '@/components/ConfirmAction.vue'
import RemovedWorkouts from '@/components/RemovedWorkouts.vue'
import TodaysPlanCard from '@/components/TodaysPlanCard.vue'
import * as activityService from '@/services/activity'
import * as conversationService from '@/services/conversations'
import * as planService from '@/services/workoutPlans'
import * as workoutService from '@/services/workouts'
import { useActivityStore } from '@/stores/activity'
import { useChatStore } from '@/stores/chat'
import { useWorkoutPlanStore } from '@/stores/workoutPlan'
import type { Conversation, Message, WorkoutPlan, WorkoutSession } from '@/types'

vi.mock('@/services/activity')
vi.mock('@/services/workouts')
vi.mock('@/services/workoutPlans')
vi.mock('@/services/conversations')
vi.mock('@/services/exerciseImages')

const removed = { id: 4, logged_date: '2026-12-01', voided_at: '2026-12-02T00:00:00Z', exercises: [] } as unknown as WorkoutSession

const plan = {
  id: 1,
  planned_date: '2026-12-15',
  title: 'Today',
  activity_type: 'strength',
  status: 'planned',
  reasoning_factors: [],
  exercises: [
    {
      id: 7,
      exercise_name: 'Bench',
      status: 'pending',
      planned_sets: 3,
      planned_reps: 5,
      planned_weight_kg: 200,
      planned_duration_seconds: null,
      performance: null,
      load_warning: 'evidence_removed',
      draft: { sets: [{ reps: 5, weight_kg: 70, duration_seconds: null, completed: true }] },
    },
  ],
} as unknown as WorkoutPlan

describe('removed workouts, set-aside sets and weight warnings', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    vi.mocked(activityService.fetchActivity).mockResolvedValue([])
    vi.mocked(workoutService.fetchWorkouts).mockResolvedValue([])
    vi.mocked(workoutService.fetchUnlistedWorkouts).mockResolvedValue([])
    vi.mocked(workoutService.fetchRemovedWorkouts).mockResolvedValue([removed])
  })

  it('reads removed workouts only when asked and restores only after confirmation', async () => {
    const wrapper = mount(RemovedWorkouts)
    expect(workoutService.fetchRemovedWorkouts).not.toHaveBeenCalled()

    await wrapper.find('[data-test="toggle-removed"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-test="restore"]').trigger('click')
    expect(workoutService.restoreWorkout).not.toHaveBeenCalled()

    await wrapper.find('[data-test="confirm"]').trigger('click')
    await flushPromises()

    expect(workoutService.restoreWorkout).toHaveBeenCalledWith(4)
  })

  it('shows why a restore was refused and keeps the workout listed', async () => {
    vi.mocked(workoutService.restoreWorkout).mockRejectedValue({ response: { data: { message: 'Recorded again since.' } } })
    const wrapper = mount(RemovedWorkouts)
    await wrapper.find('[data-test="toggle-removed"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-test="restore"]').trigger('click')
    await wrapper.find('[data-test="confirm"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toBe('Recorded again since.')
    expect(useActivityStore().removed).toHaveLength(1)
  })

  it('warns when another workout already has that date', async () => {
    useActivityStore().workouts = [{ id: 9, logged_date: '2026-12-01' } as WorkoutSession]
    const wrapper = mount(RemovedWorkouts)
    await wrapper.find('[data-test="toggle-removed"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-test="restore"]').trigger('click')

    expect(wrapper.find('[data-test="confirm-note"]').exists()).toBe(true)
  })

  it('puts focus on the safe choice, takes it on Escape, and keeps both buttons touch sized', async () => {
    const wrapper = mount(ConfirmAction, {
      props: { question: 'Remove?', confirmLabel: 'Remove', cancelLabel: 'Cancel', danger: true },
      attachTo: document.body,
    })

    expect(document.activeElement).toBe(wrapper.find('[data-test="cancel"]').element)
    await wrapper.find('[role="group"]').trigger('keydown', { key: 'Escape' })
    expect(wrapper.emitted('cancel')).toHaveLength(1)
    expect(wrapper.emitted('confirm')).toBeUndefined()
    for (const button of wrapper.findAll('button')) expect(button.classes()).toContain('min-h-11')
    wrapper.unmount()
  })

  it('returns focus to the button that opened a question', async () => {
    useWorkoutPlanStore().today = plan
    const wrapper = mount(TodaysPlanCard, { attachTo: document.body })
    const opener = wrapper.find('[data-testid="discard"]').element as HTMLButtonElement
    opener.focus()

    await wrapper.find('[data-testid="discard"]').trigger('click')
    await wrapper.find('[data-test="cancel"]').trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(opener)
    wrapper.unmount()
  })

  it('shows the set-aside sets and the weight warning, and discards only after confirmation', async () => {
    useWorkoutPlanStore().today = plan
    vi.mocked(planService.fetchPlanForDate).mockResolvedValue(plan)
    const wrapper = mount(TodaysPlanCard)

    expect(wrapper.find('[data-testid="load-warning"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="set-aside"]').text()).toContain('70')

    await wrapper.find('[data-testid="discard"]').trigger('click')
    expect(planService.discardDraft).not.toHaveBeenCalled()
    await wrapper.find('[data-test="confirm"]').trigger('click')
    await flushPromises()

    expect(planService.discardDraft).toHaveBeenCalledWith(1, 7)
  })

  it('resends a failed coach message under the same id and a later one under a new id', async () => {
    vi.mocked(conversationService.fetchConversations).mockResolvedValue([{ id: 1 } as Conversation])
    vi.mocked(conversationService.fetchMessages).mockResolvedValue([])
    vi.mocked(conversationService.sendMessage).mockRejectedValueOnce(new Error('response lost')).mockResolvedValue({ id: 2 } as Message)
    const chat = useChatStore()

    await chat.send('I benched 80')
    await chat.send('I benched 80')
    await chat.send('I benched 80')

    const ids = vi.mocked(conversationService.sendMessage).mock.calls.map((call) => call[2])
    expect(ids[1]).toBe(ids[0])
    expect(ids[2]).not.toBe(ids[0])
  })
})
