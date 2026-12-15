<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

import ConfirmAction from '@/components/ConfirmAction.vue'
import WorkoutSessionSummary from '@/components/WorkoutSessionSummary.vue'
import { useActivityStore } from '@/stores/activity'
import type { WorkoutSession } from '@/types'
import { errorRef } from '@/utils/errors'
import { formatDate } from '@/utils/format'

const { t } = useI18n()
const store = useActivityStore()

const open = ref(false)
const loading = ref(false)
const confirming = ref<number | null>(null)
const busy = ref(false)
const failure = errorRef()
const error = failure.message

async function toggle() {
  open.value = !open.value
  if (!open.value) return

  loading.value = true
  failure.clear()

  try {
    await store.loadRemoved()
  } catch (e: unknown) {
    failure.fail(e, 'activityLoad')
  } finally {
    loading.value = false
  }
}

/** Said, never blocked: two workouts on one day can both be real. */
function sameDateNote(session: WorkoutSession): string | undefined {
  return store.workouts.some((w) => w.logged_date === session.logged_date) ? t('activity.removed.sameDate') : undefined
}

async function restore(id: number) {
  if (busy.value) return

  busy.value = true
  failure.clear()

  try {
    await store.restore(id)
    confirming.value = null
  } catch (e: unknown) {
    // The server says why when the plan has moved on; nothing was changed.
    failure.fail(e, 'activityChange')
    confirming.value = null
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="space-y-2 text-sm">
    <button type="button" data-test="toggle-removed" class="min-h-11 rounded-lg px-2 py-2 font-semibold text-slate-700 underline" :aria-expanded="open" @click="toggle">
      {{ open ? t('activity.removed.hide') : t('activity.removed.show') }}
    </button>

    <div v-if="open" class="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-4">
      <p class="text-slate-600">{{ t('activity.removed.explain') }}</p>
      <p v-if="loading" class="text-slate-400" role="status">{{ t('common.loading') }}</p>
      <p v-else-if="!error && store.removed.length === 0" class="text-slate-400">{{ t('activity.removed.empty') }}</p>

      <ul v-if="!loading" class="space-y-2">
        <li v-for="session in store.removed" :key="session.id" class="rounded-lg bg-white px-3 py-2">
          <p class="font-medium text-slate-800">{{ formatDate(session.logged_date) }}</p>
          <WorkoutSessionSummary :session="session" />

          <ConfirmAction
            v-if="confirming === session.id"
            class="mt-2"
            :question="t('activity.removed.question')"
            :note="sameDateNote(session)"
            :confirm-label="t('activity.removed.restore')"
            :cancel-label="t('activity.remove.cancel')"
            :busy="busy"
            @confirm="restore(session.id)"
            @cancel="confirming = null"
          />
          <button v-show="confirming !== session.id" type="button" data-test="restore" class="mt-2 min-h-11 rounded-lg border border-slate-300 px-4 py-2" @click="confirming = session.id">
            {{ t('activity.removed.restore') }}
          </button>
        </li>
      </ul>

      <p v-if="error" role="alert" class="text-red-600">{{ error }}</p>
    </div>
  </section>
</template>
