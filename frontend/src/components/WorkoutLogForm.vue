<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import { useRequestId } from '@/composables/useRequestId'
import { ICON_SIZE, icons } from '@/constants/icons'
import { useActivityStore } from '@/stores/activity'
import { errorRef } from '@/utils/errors'

const { t } = useI18n()
const activityStore = useActivityStore()

interface ExerciseDraft {
  exercise_name: string
  sets: number | undefined
  reps: number | undefined
  weight_kg: number | undefined
}

const form = reactive({
  duration_minutes: 45,
  notes: '',
  exercises: [{ exercise_name: '', sets: undefined, reps: undefined, weight_kg: undefined }] as ExerciseDraft[],
})

function addExercise() {
  form.exercises.push({ exercise_name: '', sets: undefined, reps: undefined, weight_kg: undefined })
}

function removeExercise(index: number) {
  form.exercises.splice(index, 1)
}

const saving = ref(false)
const request = useRequestId()
const failure = errorRef()
const saveError = failure.message

async function submit() {
  // A second click (or Enter) while the first is on its way must not save the workout twice.
  if (saving.value) return

  saving.value = true
  failure.clear()

  try {
    const payload = {
      duration_minutes: form.duration_minutes,
      notes: form.notes || undefined,
      exercises: form.exercises
        .filter((e) => e.exercise_name.trim() !== '')
        .map((e) => ({ ...e })),
    }
    await activityStore.logWorkout({ ...payload, client_request_id: request.idFor(payload) })
    request.settle()

    form.notes = ''
    form.exercises = [{ exercise_name: '', sets: undefined, reps: undefined, weight_kg: undefined }]
  } catch (e: unknown) {
    // Nothing was confirmed, so what was typed stays for another try.
    failure.fail(e, 'activitySave')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="space-y-3 rounded-xl border border-slate-200 bg-white p-4" @submit.prevent="submit">
    <p class="flex items-center gap-1.5 text-sm font-medium text-slate-700">
      <FontAwesomeIcon :icon="icons.activityType.strength" :class="[ICON_SIZE.sm, 'text-slate-400']" />
      {{ t('activity.workout.title') }}
    </p>

    <div
      v-for="(exercise, index) in form.exercises"
      :key="index"
      class="flex flex-wrap items-center gap-2"
    >
      <input
        v-model="exercise.exercise_name"
        type="text"
        :placeholder="t('activity.workout.exercise')"
        class="min-w-0 flex-1 rounded-lg border border-slate-300 px-2 py-1.5 text-sm"
      />
      <input
        v-model.number="exercise.sets"
        type="number"
        :placeholder="t('activity.workout.sets')"
        class="w-16 rounded-lg border border-slate-300 px-2 py-1.5 text-sm"
      />
      <input
        v-model.number="exercise.reps"
        type="number"
        :placeholder="t('activity.workout.reps')"
        class="w-16 rounded-lg border border-slate-300 px-2 py-1.5 text-sm"
      />
      <input
        v-model.number="exercise.weight_kg"
        type="number"
        :placeholder="t('activity.workout.kg')"
        class="w-16 rounded-lg border border-slate-300 px-2 py-1.5 text-sm"
      />
      <button
        v-if="form.exercises.length > 1"
        type="button"
        class="text-slate-400 hover:text-red-500"
        :aria-label="t('a11y.removeExercise')"
        @click="removeExercise(index)"
      >
        <FontAwesomeIcon :icon="icons.action.delete" :class="ICON_SIZE.xs" />
      </button>
    </div>

    <button
      type="button"
      class="flex items-center gap-1 text-xs font-medium text-brand-600"
      @click="addExercise"
    >
      <FontAwesomeIcon :icon="icons.action.add" :class="ICON_SIZE.xs" />
      {{ t('activity.workout.add') }}
    </button>

    <div class="flex items-center gap-3">
      <label class="text-sm text-slate-600">
        {{ t('activity.workout.duration') }}
        <input
          v-model.number="form.duration_minutes"
          type="number"
          class="ml-1 w-20 rounded-lg border border-slate-300 px-2 py-1.5 text-sm"
        />
        {{ t('activity.workout.minutes') }}
      </label>
    </div>

    <input
      v-model="form.notes"
      type="text"
      :placeholder="t('activity.workout.notes')"
      class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
    />

    <button
      type="submit"
      :disabled="saving"
      class="disabled:opacity-60 flex w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700"
    >
      <FontAwesomeIcon :icon="icons.action.add" :class="ICON_SIZE.sm" />
      {{ t('activity.workout.submit') }}
    </button>
    <p v-if="saveError" role="alert" class="text-sm text-red-600">{{ saveError }}</p>
  </form>
</template>
