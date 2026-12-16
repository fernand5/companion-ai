<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import ErrorNotice from '@/components/ErrorNotice.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import * as authService from '@/services/auth'
import { useAuthStore } from '@/stores/auth'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

/**
 * Says why the AI coach is closed to this account, and what (if anything) the person can do about it. The server
 * enforces it on every AI call; this only explains. Nothing here can open the coach for an account the server has
 * restricted: a restricted account only reads.
 */
const { t } = useI18n()
const auth = useAuthStore()

const access = computed(() => auth.user?.ai_access)
const canConfirm = computed(() => access.value?.reason === 'age_unconfirmed' && !!auth.user?.age_confirmation_available)

const adult = ref(false)
const birthYear = ref<number | null>(null)
const submitting = ref(false)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))
const maxBirthYear = new Date().getFullYear() - 18

async function confirm() {
  failure.value = null
  submitting.value = true

  try {
    auth.updateUser(await authService.confirmAge({ adult_confirmation: adult.value, birth_year: birthYear.value as number }))
  } catch (e: unknown) {
    failure.value = errorState(e, 'ageConfirm')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <section v-if="access && !access.allowed" class="space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" role="note" data-testid="ai-access-notice" :data-reason="access.reason">
    <h2 class="flex items-center gap-2 font-semibold">
      <FontAwesomeIcon :icon="icons.info" :class="ICON_SIZE.sm" />
      {{ t('account.ageGate.unconfirmedTitle') }}
    </h2>

    <p v-if="access.reason === 'age_unconfirmed'">{{ t('account.ageGate.unconfirmed') }}</p>
    <p v-else-if="access.reason === 'profile_under_18'">{{ t('account.ageGate.profileUnder18') }}</p>
    <template v-else-if="access.reason === 'notice_not_accepted'">
      <p>{{ t('account.ageGate.noticeNotAccepted') }}</p>
      <RouterLink :to="{ name: 'notices' }" class="inline-flex min-h-11 items-center font-medium underline">{{ t('account.notices.title') }}</RouterLink>
    </template>
    <p v-else>{{ t('account.ageGate.restricted') }}</p>

    <form v-if="canConfirm" class="space-y-2" @submit.prevent="confirm">
      <label class="flex min-h-11 items-center gap-3">
        <input v-model="adult" type="checkbox" class="h-5 w-5" data-testid="age-adult" />
        {{ t('account.ageGate.confirmLabel') }}
      </label>
      <label class="block">
        {{ t('account.ageGate.birthYear') }}
        <input v-model.number="birthYear" type="number" inputmode="numeric" min="1900" :max="maxBirthYear" required class="mt-1 block min-h-11 w-full max-w-[10rem] rounded-lg border border-amber-300 bg-white px-3 py-2" data-testid="age-year" />
      </label>
      <ErrorNotice v-if="error" :message="error" />
      <button type="submit" :disabled="!adult || birthYear === null || submitting" class="min-h-11 rounded-lg bg-brand-600 px-4 py-2 font-semibold text-white disabled:opacity-60" data-testid="age-submit">
        {{ submitting ? t('account.ageGate.confirming') : t('account.ageGate.confirmSubmit') }}
      </button>
    </form>
    <p v-else-if="access.reason === 'age_unconfirmed'" class="text-xs">{{ t('account.ageGate.contactOperator') }}</p>
  </section>
</template>
