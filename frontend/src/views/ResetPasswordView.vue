<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import LanguageSelector from '@/components/LanguageSelector.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import * as authService from '@/services/auth'
import { useAuthStore } from '@/stores/auth'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

const { t } = useI18n()
const auth = useAuthStore()

const token = ref('')
const email = ref('')
const password = ref('')
const confirmation = ref('')
const submitting = ref(false)
const done = ref<string | null>(null)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))
const incomplete = computed(() => !token.value || !email.value)

onMounted(() => {
  // The link carries the token after `#`, which is never sent to a server or in a Referer. Read it once, then take
  // it out of the address bar so it is not left in history, a screenshot or a shared URL.
  const params = new URLSearchParams(window.location.hash.replace(/^#/, ''))
  token.value = params.get('token') ?? ''
  email.value = params.get('email') ?? ''
  window.history.replaceState(window.history.state, '', window.location.pathname)
})

async function submit() {
  failure.value = null
  submitting.value = true

  try {
    done.value = (
      await authService.resetPassword({
        email: email.value,
        token: token.value,
        password: password.value,
        password_confirmation: confirmation.value,
      })
    ).message
    // Every session was ended by the server; this device forgets its own token too.
    auth.clearSession()
    token.value = ''
  } catch (e: unknown) {
    failure.value = errorState(e, 'resetFailed')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center bg-slate-50 px-4">
    <div class="w-full max-w-sm rounded-2xl bg-white p-8 shadow-sm">
      <h1 class="text-xl font-semibold text-slate-900">{{ t('account.reset.title') }}</h1>

      <div v-if="done" class="mt-6 space-y-4" role="status" data-testid="reset-done">
        <p class="rounded-lg bg-brand-50 p-3 text-sm text-slate-700">{{ done }}</p>
        <RouterLink :to="{ name: 'login' }" class="flex min-h-11 w-full items-center justify-center rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white">
          {{ t('account.reset.login') }}
        </RouterLink>
      </div>

      <div v-else-if="incomplete" class="mt-6 space-y-4" role="alert" data-testid="reset-missing">
        <p class="text-sm text-slate-600">{{ t('account.reset.missing') }}</p>
        <RouterLink :to="{ name: 'forgot-password' }" class="inline-flex min-h-11 items-center font-medium text-brand-600">
          {{ t('account.reset.newLink') }}
        </RouterLink>
      </div>

      <form v-else class="mt-6 space-y-4" @submit.prevent="submit">
        <p class="text-sm text-slate-500">{{ t('account.reset.subtitle') }}</p>
        <div>
          <label class="block text-sm font-medium text-slate-700" for="password">{{ t('account.reset.password') }}</label>
          <input
            id="password"
            v-model="password"
            type="password"
            required
            minlength="8"
            autocomplete="new-password"
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>
        <div>
          <label class="block text-sm font-medium text-slate-700" for="confirmation">{{ t('account.reset.confirm') }}</label>
          <input
            id="confirmation"
            v-model="confirmation"
            type="password"
            required
            minlength="8"
            autocomplete="new-password"
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>

        <div v-if="error" class="space-y-1" role="alert">
          <p class="flex items-center gap-1.5 text-sm text-red-600">
            <FontAwesomeIcon :icon="icons.warning" :class="ICON_SIZE.sm" />
            {{ error }}
          </p>
          <RouterLink :to="{ name: 'forgot-password' }" class="inline-flex min-h-11 items-center text-sm font-medium text-brand-600">
            {{ t('account.reset.newLink') }}
          </RouterLink>
        </div>

        <button
          type="submit"
          :disabled="submitting"
          class="flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60"
        >
          <FontAwesomeIcon v-if="submitting" :icon="icons.loading" :class="ICON_SIZE.sm" spin />
          {{ submitting ? t('account.reset.submitting') : t('account.reset.submit') }}
        </button>
      </form>

      <div class="mt-6 border-t border-slate-100 pt-4">
        <LanguageSelector scope="guest" />
      </div>
    </div>
  </div>
</template>
