<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import CoachingStyleSettings from '@/components/CoachingStyleSettings.vue'
import ErrorNotice from '@/components/ErrorNotice.vue'
import LanguageSelector from '@/components/LanguageSelector.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import { ACTIVITY_CODES, FITNESS_LEVELS, LIMITATION_CODES, STANDALONE_LIMITATIONS, WEEK_DAYS } from '@/constants/profileChoices'
import * as onboardingService from '@/services/onboarding'
import { useAuthStore } from '@/stores/auth'
import { useProfileStore } from '@/stores/profile'
import type { ActivityCode, LimitationCode } from '@/types'
import { dayName } from '@/utils/format'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

/**
 * Guided setup. It reuses the profile: every step loads what is already there and saves only the fields on that step,
 * so nothing is asked twice, nothing else in the profile is touched, and leaving loses nothing. Required answers (level,
 * main goal, the limitations question) are enforced when the setup is finished, never to get past a step.
 */
const { t } = useI18n()
const auth = useAuthStore()
const profileStore = useProfileStore()
const router = useRouter()

const STEPS = ['about', 'training', 'limits', 'coach', 'review'] as const
const step = ref(0)
const saving = ref(false)
const loaded = ref(false)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))
const missing = ref<string[]>([])
const completed = computed(() => auth.user?.onboarding.status === 'completed')

const form = reactive({
  fitness_level: '' as string,
  primary_goal: '',
  secondary_goal: '',
  days: [] as number[],
  duration: null as number | null,
  equipment: '',
  activities: [] as ActivityCode[],
  limitations: null as LimitationCode[] | null,
})

function fillFromProfile() {
  const p = profileStore.profile
  if (!p) return

  form.fitness_level = p.fitness_level ?? ''
  form.primary_goal = p.primary_goal ?? ''
  form.secondary_goal = p.secondary_goal ?? ''
  form.days = [...(p.preferred_training_days ?? [])]
  form.duration = p.preferred_training_duration_minutes
  form.equipment = (p.equipment ?? []).join(', ')
  form.activities = [...(p.preferred_activities ?? [])]
  form.limitations = p.limitations ? [...p.limitations] : null
}

onMounted(async () => {
  await profileStore.load()
  fillFromProfile()
  loaded.value = true

  const saved = auth.user?.onboarding.status === 'in_progress' ? auth.user.onboarding.step : 0
  step.value = Math.min(Math.max(saved, 0), STEPS.length - 1)
})

/** Only the fields that belong to the step on screen. */
function payloadFor(index: number) {
  switch (STEPS[index]) {
    case 'about':
      return {
        fitness_level: form.fitness_level || undefined,
        primary_goal: form.primary_goal.trim() || undefined,
        secondary_goal: form.secondary_goal.trim() || undefined,
      }
    case 'training':
      return {
        preferred_training_days: form.days,
        preferred_training_duration_minutes: form.duration ?? undefined,
        equipment: form.equipment ? form.equipment.split(',').map((e) => e.trim()).filter(Boolean) : [],
        preferred_activities: form.activities,
      }
    case 'limits':
      return form.limitations ? { limitations: form.limitations } : {}
    default:
      return {}
  }
}

async function goTo(next: number) {
  failure.value = null
  saving.value = true

  try {
    const payload = payloadFor(step.value)
    if (Object.keys(payload).length > 0) await profileStore.save(payload)
    auth.updateUser(await onboardingService.saveStep(next))
    step.value = next
  } catch (e: unknown) {
    failure.value = errorState(e, 'onboardingSave')
  } finally {
    saving.value = false
  }
}

async function finish() {
  failure.value = null
  missing.value = []
  saving.value = true

  try {
    auth.updateUser(await onboardingService.complete())
    router.push('/')
  } catch (e: unknown) {
    const body = (e as { response?: { data?: { missing?: string[] } } }).response?.data
    if (body?.missing) {
      missing.value = body.missing
      // Take the person to the first thing that is missing.
      step.value = body.missing.includes('limitations') && body.missing.length === 1 ? 2 : 0
      // The list above says exactly what is missing; the server's general sentence would only repeat it.
      return
    }
    failure.value = errorState(e, 'onboardingSave')
  } finally {
    saving.value = false
  }
}

async function skip() {
  failure.value = null
  saving.value = true

  try {
    auth.updateUser(await onboardingService.skip())
    router.push('/')
  } catch (e: unknown) {
    failure.value = errorState(e, 'onboardingSave')
  } finally {
    saving.value = false
  }
}

function toggleDay(day: number) {
  form.days = form.days.includes(day) ? form.days.filter((d) => d !== day) : [...form.days, day].sort()
}

function toggleActivity(code: ActivityCode) {
  form.activities = form.activities.includes(code) ? form.activities.filter((a) => a !== code) : [...form.activities, code]
}

function toggleLimitation(code: LimitationCode) {
  const current = form.limitations ?? []

  if (STANDALONE_LIMITATIONS.includes(code)) {
    form.limitations = current.includes(code) ? null : [code]

    return
  }

  const without = current.filter((c) => !STANDALONE_LIMITATIONS.includes(c))
  const next = without.includes(code) ? without.filter((c) => c !== code) : [...without, code]
  form.limitations = next.length > 0 ? next : null
}

const missingText = computed(() => {
  const names = missing.value.map((m) => (m === 'fitness_level' ? t('account.onboarding.missingLevel') : m === 'primary_goal' ? t('account.onboarding.missingGoal') : t('account.onboarding.missingLimits')))

  return names.length ? t('account.onboarding.missing', { fields: names.join(', ') }) : null
})

type Level = (typeof FITNESS_LEVELS)[number]
const levelText = (level: Level) => t(`profile.levels.${level}`)

const reviewRows = computed(() => [
  { label: t('account.onboarding.level'), value: form.fitness_level ? levelText(form.fitness_level as Level) : null },
  { label: t('account.onboarding.goal'), value: form.primary_goal || null },
  { label: t('account.onboarding.days'), value: form.days.length ? form.days.map((d) => dayName(d)).join(', ') : null },
  { label: t('account.onboarding.equipment'), value: form.equipment || null },
  { label: t('account.onboarding.activities'), value: form.activities.length ? form.activities.map((a) => t(`account.onboarding.activitiesList.${a}`)).join(', ') : null },
  { label: t('account.onboarding.limits'), value: form.limitations?.length ? form.limitations.map((l) => t(`account.onboarding.limitations.${l}`)).join(', ') : null },
])

const chip = (on: boolean) => (on ? 'border-brand-600 bg-brand-50 text-brand-800 ring-1 ring-brand-600' : 'border-slate-300 bg-white text-slate-700')
</script>

<template>
  <div class="mx-auto min-h-screen max-w-xl space-y-4 bg-slate-50 p-4 sm:p-6">
    <header class="space-y-1">
      <h1 class="text-xl font-semibold text-slate-900">{{ t('account.onboarding.title') }}</h1>
      <p class="text-sm text-slate-500" data-testid="step-label">
        {{ t('account.onboarding.stepOf', { current: step + 1, total: STEPS.length }) }} · {{ t(`account.onboarding.steps.${STEPS[step]}`) }}
      </p>
      <div class="h-1.5 overflow-hidden rounded bg-slate-200" role="progressbar" :aria-valuenow="step + 1" aria-valuemin="1" :aria-valuemax="STEPS.length">
        <div class="h-full bg-brand-600" :style="{ width: `${((step + 1) / STEPS.length) * 100}%` }" />
      </div>
      <p class="text-xs text-slate-500">{{ t('account.onboarding.resumeHint') }}</p>
    </header>

    <div v-if="!loaded" class="flex items-center gap-2 py-8 text-slate-400" role="status">
      <FontAwesomeIcon :icon="icons.loading" :class="ICON_SIZE.md" spin />
      {{ t('common.loading') }}
    </div>

    <section v-else class="space-y-5 rounded-xl border border-slate-200 bg-white p-4">
      <!-- 1. About -->
      <template v-if="STEPS[step] === 'about'">
        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-800">{{ t('account.onboarding.level') }} <span class="text-xs font-normal text-red-700">{{ t('account.onboarding.required') }}</span></legend>
          <p class="text-xs text-slate-500">{{ t('account.onboarding.levelHint') }}</p>
          <label v-for="level in FITNESS_LEVELS" :key="level" class="flex min-h-11 items-center gap-3 rounded-lg border px-3 text-sm" :class="chip(form.fitness_level === level)">
            <input v-model="form.fitness_level" type="radio" name="level" :value="level" class="h-5 w-5" :data-testid="`level-${level}`" />
            {{ t(`profile.levels.${level}`) }}
          </label>
        </fieldset>
        <label class="block text-sm font-medium text-slate-800">
          {{ t('account.onboarding.goal') }} <span class="text-xs font-normal text-red-700">{{ t('account.onboarding.required') }}</span>
          <input v-model="form.primary_goal" type="text" maxlength="255" :placeholder="t('account.onboarding.goalPlaceholder')" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal" data-testid="goal" />
        </label>
        <label class="block text-sm font-medium text-slate-800">
          {{ t('account.onboarding.secondaryGoal') }}
          <input v-model="form.secondary_goal" type="text" maxlength="255" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal" />
        </label>
      </template>

      <!-- 2. Training -->
      <template v-else-if="STEPS[step] === 'training'">
        <p class="text-xs text-slate-500">{{ t('account.onboarding.optional') }}</p>
        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-800">{{ t('account.onboarding.days') }}</legend>
          <div class="flex flex-wrap gap-2">
            <button v-for="day in WEEK_DAYS" :key="day" type="button" class="min-h-11 min-w-11 rounded-lg border px-3 text-sm" :class="chip(form.days.includes(day))" :aria-pressed="form.days.includes(day)" @click="toggleDay(day)">
              {{ dayName(day) }}
            </button>
          </div>
        </fieldset>
        <label class="block text-sm font-medium text-slate-800">
          {{ t('account.onboarding.duration') }}
          <input v-model.number="form.duration" type="number" min="5" max="240" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal" />
        </label>
        <label class="block text-sm font-medium text-slate-800">
          {{ t('account.onboarding.equipment') }}
          <input v-model="form.equipment" type="text" :placeholder="t('account.onboarding.equipmentPlaceholder')" class="mt-1 min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal" />
        </label>
        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-800">{{ t('account.onboarding.activities') }}</legend>
          <div class="flex flex-wrap gap-2">
            <button v-for="code in ACTIVITY_CODES" :key="code" type="button" class="min-h-11 rounded-lg border px-3 text-sm" :class="chip(form.activities.includes(code))" :aria-pressed="form.activities.includes(code)" @click="toggleActivity(code)">
              {{ t(`account.onboarding.activitiesList.${code}`) }}
            </button>
          </div>
        </fieldset>
      </template>

      <!-- 3. Limits and recovery -->
      <template v-else-if="STEPS[step] === 'limits'">
        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-800">{{ t('account.onboarding.limits') }} <span class="text-xs font-normal text-red-700">{{ t('account.onboarding.required') }}</span></legend>
          <p class="text-xs text-slate-500">{{ t('account.onboarding.limitsHint') }}</p>
          <div class="flex flex-wrap gap-2">
            <button v-for="code in [...STANDALONE_LIMITATIONS, ...LIMITATION_CODES]" :key="code" type="button" class="min-h-11 rounded-lg border px-3 text-sm" :class="chip(!!form.limitations?.includes(code))" :aria-pressed="!!form.limitations?.includes(code)" :data-testid="`limit-${code}`" @click="toggleLimitation(code)">
              {{ t(`account.onboarding.limitations.${code}`) }}
            </button>
          </div>
        </fieldset>
        <p class="rounded-lg bg-amber-50 p-3 text-xs text-amber-900">{{ t('account.onboarding.limitsDisclaimer') }}</p>
        <p class="text-xs text-slate-500">{{ t('account.onboarding.recoveryNote') }}</p>
      </template>

      <!-- 4. Coach -->
      <template v-else-if="STEPS[step] === 'coach'">
        <CoachingStyleSettings />
        <LanguageSelector scope="account" />
        <p class="text-xs text-slate-500">{{ t('account.onboarding.unitsNote') }}</p>
      </template>

      <!-- 5. Review -->
      <template v-else>
        <p class="text-sm text-slate-600">{{ t('account.onboarding.reviewIntro') }}</p>
        <dl class="space-y-2 text-sm" data-testid="review">
          <div v-for="row in reviewRows" :key="row.label">
            <dt class="text-slate-500">{{ row.label }}</dt>
            <dd class="font-medium text-slate-900">{{ row.value ?? t('account.onboarding.reviewEmpty') }}</dd>
          </div>
        </dl>
        <p class="text-xs text-slate-500">{{ t('account.onboarding.editLater') }}</p>
      </template>

      <p v-if="missingText" class="text-sm text-red-700" role="alert" data-testid="missing">{{ missingText }}</p>
      <ErrorNotice v-if="error" :message="error" />

      <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-4">
        <button v-if="step > 0" type="button" :disabled="saving" class="min-h-11 rounded-lg border border-slate-300 px-4 py-2 text-sm" data-testid="back" @click="goTo(step - 1)">
          {{ t('account.onboarding.back') }}
        </button>
        <button v-if="step < STEPS.length - 1" type="button" :disabled="saving" class="min-h-11 flex-1 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60" data-testid="next" @click="goTo(step + 1)">
          {{ saving ? t('account.onboarding.saving') : t('account.onboarding.next') }}
        </button>
        <button v-else type="button" :disabled="saving" class="min-h-11 flex-1 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60" data-testid="finish" @click="finish">
          {{ saving ? t('account.onboarding.finishing') : t('account.onboarding.finish') }}
        </button>
        <button v-if="!completed" type="button" :disabled="saving" class="min-h-11 px-3 text-sm text-slate-600 underline" data-testid="skip" @click="skip">
          {{ t('account.onboarding.skip') }}
        </button>
      </div>
    </section>
  </div>
</template>
