<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'

import ActivityHistoryItem from '@/components/ActivityHistoryItem.vue'
import ActivityQuickLogForm from '@/components/ActivityQuickLogForm.vue'
import ErrorNotice from '@/components/ErrorNotice.vue'
import WeightLogForm from '@/components/WeightLogForm.vue'
import RemovedWorkouts from '@/components/RemovedWorkouts.vue'
import { useAuthStore } from '@/stores/auth'
import UnlistedWorkouts from '@/components/UnlistedWorkouts.vue'
import WorkoutLogForm from '@/components/WorkoutLogForm.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import { useActivityStore } from '@/stores/activity'

const { t } = useI18n()
const activityStore = useActivityStore()
const auth = useAuthStore()

onMounted(() => {
  activityStore.load()
})

function sessionFor(log: { workout_session_id: number | null }) {
  return log.workout_session_id === null
    ? undefined
    : activityStore.workouts.find((session) => session.id === log.workout_session_id)
}

const timeline = computed(() =>
  [...activityStore.logs].sort((a, b) => (a.logged_date < b.logged_date ? 1 : -1)),
)
</script>

<template>
  <div class="mx-auto max-w-2xl space-y-6 p-4 sm:p-6">
    <h1 class="text-lg font-semibold text-slate-900">{{ t('activity.title') }}</h1>

    <div class="grid gap-4 sm:grid-cols-2">
      <ActivityQuickLogForm />
      <div class="space-y-4">
        <WorkoutLogForm />
        <WeightLogForm @logged="activityStore.load()" />
      </div>
    </div>

    <p
      v-if="auth.user?.features.voiding === false"
      class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900"
      role="note"
      data-testid="removal-unavailable"
    >
      {{ t('account.account.removalUnavailable') }}
    </p>

    <UnlistedWorkouts />

    <section>
      <h2 class="mb-2 flex items-center gap-1.5 text-sm font-semibold text-slate-700">
        <FontAwesomeIcon :icon="icons.history" :class="[ICON_SIZE.sm, 'text-slate-400']" />
        {{ t('activity.history') }}
      </h2>
      <p v-if="activityStore.loading" class="flex items-center gap-1.5 text-sm text-slate-400">
        <FontAwesomeIcon :icon="icons.loading" :class="ICON_SIZE.sm" spin />
        {{ t('common.loading') }}
      </p>
      <ErrorNotice
        v-else-if="activityStore.error"
        :message="activityStore.error"
        :on-retry="activityStore.load"
      />
      <p v-else-if="timeline.length === 0" class="flex items-center gap-1.5 text-sm text-slate-400">
        <FontAwesomeIcon :icon="icons.activityFallback" :class="ICON_SIZE.sm" />
        {{ t('activity.empty') }}
      </p>
      <ul v-else class="space-y-2">
        <ActivityHistoryItem v-for="log in timeline" :key="log.id" :log="log" :session="sessionFor(log)" />
      </ul>
    </section>

    <RemovedWorkouts />
  </div>
</template>
