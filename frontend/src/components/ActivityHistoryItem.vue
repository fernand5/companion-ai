<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

import WorkoutSessionSummary from '@/components/WorkoutSessionSummary.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import { useActivityStore } from '@/stores/activity'
import type { ActivityLog, WorkoutSession } from '@/types'
import { errorRef } from '@/utils/errors'
import { activityIcon, activityLabel, activitySummary, formatDate } from '@/utils/format'

const props = defineProps<{ log: ActivityLog; session?: WorkoutSession }>()

const { t } = useI18n()
const store = useActivityStore()

/** What the row is asking right now. Removing always asks first. */
const mode = ref<'idle' | 'removing' | 'correcting'>('idle')
const busy = ref(false)
const failure = errorRef()
const error = failure.message

const weight = ref<number | null>(null)
const date = ref('')

function startCorrecting() {
  weight.value = Number(props.log.metadata?.weight_kg ?? null)
  date.value = props.log.logged_date
  failure.clear()
  mode.value = 'correcting'
}

async function run(change: () => Promise<void>) {
  if (busy.value) return

  busy.value = true
  failure.clear()

  try {
    await change()
    mode.value = 'idle'
  } catch (e: unknown) {
    failure.fail(e, 'activityChange')
  } finally {
    busy.value = false
  }
}

const remove = () => run(() => store.remove(props.log.id))
const correct = () => run(() => store.correctWeight(props.log.id, Number(weight.value), date.value))
</script>

<template>
  <li class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm">
    <div class="flex items-center justify-between gap-2">
      <div class="flex min-w-0 items-center gap-3">
        <FontAwesomeIcon :icon="activityIcon(log.type)" :class="[ICON_SIZE.sm, 'text-slate-500']" fixed-width />
        <div>
          <p class="font-medium text-slate-800">{{ activityLabel(log.type) }}</p>
          <p class="text-xs text-slate-500">{{ formatDate(log.logged_date) }}</p>
        </div>
      </div>
      <div class="flex items-center gap-1">
        <span class="text-right text-slate-500">{{ activitySummary(log) }}</span>
        <button
          v-if="log.type === 'weight'"
          type="button"
          data-test="correct"
          class="p-2 text-slate-400 hover:text-brand-700"
          :aria-label="t('a11y.editWeight')"
          @click="startCorrecting"
        >
          <FontAwesomeIcon :icon="icons.action.edit" :class="ICON_SIZE.sm" />
        </button>
        <button
          type="button"
          data-test="remove"
          class="p-2 text-slate-400 hover:text-red-600"
          :aria-label="t('a11y.deleteActivityLog')"
          @click="mode = 'removing'"
        >
          <FontAwesomeIcon :icon="icons.action.delete" :class="ICON_SIZE.sm" />
        </button>
      </div>
    </div>

    <WorkoutSessionSummary v-if="session" :session="session" />

    <div v-if="mode === 'removing'" class="mt-3 space-y-2 border-t border-slate-100 pt-3" role="group">
      <p class="text-slate-700">{{ t('activity.remove.question') }}</p>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          data-test="confirm-remove"
          :disabled="busy"
          class="rounded-lg bg-red-600 px-3 py-2 font-semibold text-white hover:bg-red-700 disabled:opacity-60"
          @click="remove"
        >
          {{ t('activity.remove.confirm') }}
        </button>
        <button type="button" data-test="cancel" class="rounded-lg border border-slate-300 px-3 py-2" @click="mode = 'idle'">
          {{ t('activity.remove.cancel') }}
        </button>
      </div>
    </div>

    <form v-if="mode === 'correcting'" class="mt-3 flex flex-wrap items-end gap-2 border-t border-slate-100 pt-3" @submit.prevent="correct">
      <label class="flex flex-col text-xs text-slate-500">
        {{ t('activity.correct.weight') }}
        <input v-model.number="weight" type="number" step="0.1" min="20" max="400" required class="w-24 rounded-lg border border-slate-300 px-2 py-1.5 text-sm text-slate-900" />
      </label>
      <label class="flex flex-col text-xs text-slate-500">
        {{ t('activity.correct.date') }}
        <input v-model="date" type="date" required class="rounded-lg border border-slate-300 px-2 py-1.5 text-sm text-slate-900" />
      </label>
      <button type="submit" :disabled="busy" class="rounded-lg bg-brand-600 px-3 py-2 font-semibold text-white hover:bg-brand-700 disabled:opacity-60">
        {{ t('activity.correct.save') }}
      </button>
      <button type="button" data-test="cancel" class="rounded-lg border border-slate-300 px-3 py-2" @click="mode = 'idle'">
        {{ t('activity.remove.cancel') }}
      </button>
    </form>

    <p v-if="error" role="alert" class="mt-2 text-red-600">{{ error }}</p>
  </li>
</template>
