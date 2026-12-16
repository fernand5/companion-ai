<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import { useAuthStore } from '@/stores/auth'

/** For an account that started or skipped the guided setup: a way back in. Finished and older accounts never see it. */
const { t } = useI18n()
const auth = useAuthStore()

const visible = computed(() => ['in_progress', 'skipped', 'pending'].includes(auth.user?.onboarding.status ?? 'completed'))
</script>

<template>
  <div v-if="visible" class="flex flex-wrap items-center gap-3 rounded-xl border border-brand-200 bg-brand-50 p-3 text-sm text-slate-700" data-testid="setup-banner">
    <p class="flex-1">{{ t('account.ageGate.onboardingPending') }}</p>
    <RouterLink :to="{ name: 'onboarding' }" class="inline-flex min-h-11 items-center rounded-lg bg-brand-600 px-4 py-2 font-semibold text-white">
      {{ t('account.onboarding.continueSetup') }}
    </RouterLink>
  </div>
</template>
