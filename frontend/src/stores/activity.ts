import { ref } from 'vue'
import { defineStore } from 'pinia'

import * as activityService from '@/services/activity'
import * as workoutService from '@/services/workouts'
import type { ActivityLog, WorkoutSession } from '@/types'
import type { LogActivityPayload } from '@/services/activity'
import type { LogWorkoutPayload } from '@/services/workouts'
import { errorRef } from '@/utils/errors'

export const useActivityStore = defineStore('activity', () => {
  const logs = ref<ActivityLog[]>([])
  const workouts = ref<WorkoutSession[]>([])
  /** Workouts that still count but have no History entry: shown so the user can keep or remove them. */
  const unlisted = ref<WorkoutSession[]>([])
  /** Removed workouts, read only when the user asks to see them. */
  const removed = ref<WorkoutSession[]>([])
  const loading = ref(false)
  const failure = errorRef()
  const error = failure.message

  /** Extra to the page: if it cannot be read, History still is. */
  async function loadUnlisted() {
    try {
      unlisted.value = (await workoutService.fetchUnlistedWorkouts()) ?? []
    } catch {
      unlisted.value = []
    }
  }

  async function load() {
    loading.value = true
    failure.clear()

    try {
      const [logsResult, workoutsResult] = await Promise.all([
        activityService.fetchActivity(),
        workoutService.fetchWorkouts(),
      ])
      logs.value = logsResult
      workouts.value = workoutsResult
      await loadUnlisted()
    } catch (e: unknown) {
      failure.fail(e, 'activityLoad')
    } finally {
      loading.value = false
    }
  }

  /**
   * Reads both lists again without blanking the screen. A failure here is a failed READ: it is shown with a retry and
   * never reported as a failed save, which would invite saving the same thing twice.
   */
  async function refresh() {
    try {
      const [logsResult, workoutsResult] = await Promise.all([
        activityService.fetchActivity(),
        workoutService.fetchWorkouts(),
      ])
      logs.value = logsResult
      workouts.value = workoutsResult
      failure.clear()
      await loadUnlisted()
    } catch (e: unknown) {
      failure.fail(e, 'activityLoad')
    }
  }

  async function log(payload: LogActivityPayload) {
    const created = await activityService.logActivity(payload)
    logs.value.unshift(created)
  }

  async function logWorkout(payload: LogWorkoutPayload) {
    const created = await workoutService.logWorkout(payload)
    workouts.value.unshift(created)
    // History lists activity entries, which the server creates for the session: read them back.
    await refresh()
  }

  // Each change is followed by a read of what the server now holds: removing or correcting one record can move
  // others (a whole workout, the list of workouts, what is waiting for review).
  async function remove(id: number) {
    await activityService.deleteActivity(id)
    logs.value = logs.value.filter((l) => l.id !== id)
    await refresh()
  }

  async function correctWeight(id: number, weightKg: number, loggedDate: string) {
    await activityService.updateActivity(id, { logged_date: loggedDate, metadata: { weight_kg: weightKg } })
    await refresh()
  }

  async function loadRemoved() {
    removed.value = (await workoutService.fetchRemovedWorkouts()) ?? []
  }

  async function restore(sessionId: number) {
    await workoutService.restoreWorkout(sessionId)
    removed.value = removed.value.filter((s) => s.id !== sessionId)
    await refresh()
  }

  async function removeUnlisted(sessionId: number) {
    await workoutService.deleteWorkout(sessionId)
    unlisted.value = unlisted.value.filter((s) => s.id !== sessionId)
    await refresh()
  }

  async function keepUnlisted(sessionId: number) {
    await workoutService.listWorkoutAgain(sessionId)
    unlisted.value = unlisted.value.filter((s) => s.id !== sessionId)
    await refresh()
  }

  return {
    logs,
    workouts,
    unlisted,
    loading,
    error,
    load,
    refresh,
    log,
    logWorkout,
    remove,
    correctWeight,
    removeUnlisted,
    keepUnlisted,
    removed,
    loadRemoved,
    restore,
  }
})
