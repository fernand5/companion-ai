<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

import WorkoutSessionSummary from '@/components/WorkoutSessionSummary.vue'
import { useActivityStore } from '@/stores/activity'
import { errorRef } from '@/utils/errors'
import { formatDate } from '@/utils/format'

const { t } = useI18n()
const store = useActivityStore()

/** The workout whose removal is being confirmed, and the one being changed. */
const confirming = ref<number | null>(null)
const busy = ref(false)
const failure = errorRef()
const error = failure.message

async function run(change: () => Promise<void>) {
  if (busy.value) return

  busy.value = true
  failure.clear()

  try {
    await change()
    confirming.value = null
  } catch (e: unknown) {
    failure.fail(e, 'activityChange')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="store.unlisted.length" class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm">
    <h2 class="font-semibold text-slate-800">{{ t('activity.unlisted.title') }}</h2>
    <p class="text-slate-600">{{ t('activity.unlisted.explain') }}</p>

    <ul class="space-y-2">
      <li v-for="session in store.unlisted" :key="session.id" class="rounded-lg bg-white px-3 py-2">
        <p class="font-medium text-slate-800">{{ formatDate(session.logged_date) }}</p>
        <WorkoutSessionSummary :session="session" />

        <p v-if="confirming === session.id" class="mt-2 text-slate-700">{{ t('activity.remove.question') }}</p>
        <div class="mt-2 flex flex-wrap gap-2">
          <template v-if="confirming === session.id">
            <button
              type="button"
              data-test="confirm-remove"
              :disabled="busy"
              class="rounded-lg bg-red-600 px-3 py-2 font-semibold text-white disabled:opacity-60"
              @click="run(() => store.removeUnlisted(session.id))"
            >
              {{ t('activity.remove.confirm') }}
            </button>
            <button type="button" class="rounded-lg border border-slate-300 px-3 py-2" @click="confirming = null">
              {{ t('activity.remove.cancel') }}
            </button>
          </template>
          <template v-else>
            <button
              type="button"
              data-test="keep"
              :disabled="busy"
              class="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-60"
              @click="run(() => store.keepUnlisted(session.id))"
            >
              {{ t('activity.unlisted.keep') }}
            </button>
            <button type="button" data-test="remove" class="rounded-lg border border-red-300 px-3 py-2 text-red-700" @click="confirming = session.id">
              {{ t('activity.unlisted.remove') }}
            </button>
          </template>
        </div>
      </li>
    </ul>

    <p v-if="error" role="alert" class="text-red-600">{{ error }}</p>
  </section>
</template>
