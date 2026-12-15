import api from '@/services/api'
import type { WorkoutSession } from '@/types'

export interface LogWorkoutPayload {
  logged_date?: string
  duration_minutes?: number
  notes?: string
  client_request_id?: string
  exercises?: Array<{
    exercise_name: string
    sets?: number
    reps?: number
    weight_kg?: number
    duration_seconds?: number
    notes?: string
  }>
}

export function fetchWorkouts(days = 30) {
  return api.get<WorkoutSession[]>('/workouts', { params: { days } }).then((r) => r.data)
}

export function logWorkout(payload: LogWorkoutPayload) {
  return api.post<WorkoutSession>('/workouts', payload).then((r) => r.data)
}

/** Workouts that still count but lost their History entry; the owner keeps or removes each one. */
export function fetchUnlistedWorkouts() {
  return api.get<WorkoutSession[]>('/workouts/unlisted').then((r) => r.data)
}

export function listWorkoutAgain(id: number) {
  return api.post(`/workouts/${id}/listing`)
}

export function deleteWorkout(id: number) {
  return api.delete(`/workouts/${id}`)
}

/** Workouts the user removed. They are part of no figure until restored. */
export function fetchRemovedWorkouts() {
  return api.get<WorkoutSession[]>('/workouts/removed').then((r) => r.data)
}

export function restoreWorkout(id: number) {
  return api.post(`/workouts/${id}/restore`)
}
