<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import { ICON_SIZE, icons } from '@/constants/icons'
import { useAuthStore } from '@/stores/auth'

/**
 * Shown instead of the application when a saved session could not be checked (offline, slow server, 429, 5xx). The
 * person is still signed in; nothing protected is drawn from memory while the server has not confirmed them. It
 * retries by itself when the browser comes back online, and on request.
 */
const auth = useAuthStore()
const { t } = useI18n()
const router = useRouter()

async function signOut() {
  await auth.signOutHere()
  // Full navigation so no store keeps anything from this session in memory.
  window.location.assign(router.resolve({ name: 'login' }).href)
}

const reason = computed(() => {
  switch (auth.reconnectReason) {
    case 'network':
      return t('account.reconnect.network')
    case 'timeout':
      return t('account.reconnect.timeout')
    case 'server':
      return t('account.reconnect.server')
    case 'rate_limited':
      return t('account.reconnect.rateLimited')
    default:
      return t('account.reconnect.other')
  }
})
</script>

<template>
  <div class="flex min-h-screen items-center justify-center bg-slate-50 px-4">
    <div class="w-full max-w-sm rounded-2xl bg-white p-6 shadow-sm" role="alert" data-testid="reconnect">
      <h1 class="flex items-center gap-2 text-lg font-semibold text-slate-900">
        <FontAwesomeIcon :icon="icons.warning" :class="[ICON_SIZE.md, 'text-amber-600']" />
        {{ t('account.reconnect.title') }}
      </h1>
      <p class="mt-2 text-sm text-slate-600">{{ t('account.reconnect.body') }}</p>
      <p class="mt-2 text-sm text-slate-500" data-testid="reconnect-reason">{{ reason }}</p>

      <button
        type="button"
        class="mt-4 flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60"
        :disabled="auth.checking"
        data-testid="reconnect-retry"
        @click="auth.retry()"
      >
        <FontAwesomeIcon v-if="auth.checking" :icon="icons.loading" :class="ICON_SIZE.sm" spin />
        {{ auth.checking ? t('account.reconnect.retrying') : t('account.reconnect.retry') }}
      </button>

      <button
        type="button"
        class="mt-2 min-h-11 w-full rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700"
        data-testid="reconnect-signout"
        @click="signOut"
      >
        {{ t('account.reconnect.signOut') }}
      </button>
      <p class="mt-2 text-xs text-slate-500">{{ t('account.reconnect.signOutNote') }}</p>
    </div>
  </div>
</template>
