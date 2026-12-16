<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import LanguageSelector from '@/components/LanguageSelector.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import * as authService from '@/services/auth'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

const { t } = useI18n()

const email = ref('')
const submitting = ref(false)
const sentMessage = ref<string | null>(null)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))

async function submit() {
  failure.value = null
  submitting.value = true

  try {
    // The server answers the same whether or not the address has an account; this screen says only what it said.
    sentMessage.value = (await authService.forgotPassword(email.value)).message
  } catch (e: unknown) {
    failure.value = errorState(e, 'forgotFailed')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center bg-slate-50 px-4">
    <div class="w-full max-w-sm rounded-2xl bg-white p-8 shadow-sm">
      <h1 class="text-xl font-semibold text-slate-900">{{ t('account.forgot.title') }}</h1>
      <p class="mt-1 text-sm text-slate-500">{{ t('account.forgot.subtitle') }}</p>

      <div v-if="sentMessage" class="mt-6 space-y-2 rounded-lg bg-brand-50 p-3 text-sm text-slate-700" role="status" data-testid="forgot-sent">
        <p>{{ sentMessage }}</p>
        <p class="text-slate-500">{{ t('account.forgot.sentHint') }}</p>
      </div>

      <form v-else class="mt-6 space-y-4" @submit.prevent="submit">
        <div>
          <label class="block text-sm font-medium text-slate-700" for="email">{{ t('account.forgot.email') }}</label>
          <input
            id="email"
            v-model="email"
            type="email"
            required
            autocomplete="email"
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>

        <p v-if="error" class="flex items-center gap-1.5 text-sm text-red-600" role="alert">
          <FontAwesomeIcon :icon="icons.warning" :class="ICON_SIZE.sm" />
          {{ error }}
        </p>

        <button
          type="submit"
          :disabled="submitting"
          class="flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60"
        >
          <FontAwesomeIcon v-if="submitting" :icon="icons.loading" :class="ICON_SIZE.sm" spin />
          {{ submitting ? t('account.forgot.submitting') : t('account.forgot.submit') }}
        </button>
      </form>

      <div class="mt-6 border-t border-slate-100 pt-4">
        <LanguageSelector scope="guest" />
      </div>

      <p class="mt-4 text-center text-sm">
        <RouterLink :to="{ name: 'login' }" class="inline-flex min-h-11 items-center font-medium text-brand-600">
          {{ t('account.forgot.back') }}
        </RouterLink>
      </p>
    </div>
  </div>
</template>
