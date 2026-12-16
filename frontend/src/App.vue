<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { onMounted, onUnmounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import AppShell from '@/components/AppShell.vue'
import ReconnectScreen from '@/components/ReconnectScreen.vue'
import { useDocumentTitle } from '@/composables/useDocumentTitle'
import { ICON_SIZE, icons } from '@/constants/icons'
import { useAuthStore } from '@/stores/auth'
import { requiredGate } from '@/utils/gates'

const auth = useAuthStore()
const router = useRouter()
const { t } = useI18n()

// The browser tab's title follows the page and the language on screen.
useDocumentTitle()

function handleUnauthorized() {
  auth.clearSession()
  // A full navigation, not router.push: every other store (chat, dashboard,
  // activity...) would otherwise keep the signed-out user's data in memory
  // and show it to whoever signs in next in this tab.
  window.location.assign(router.resolve({ name: 'login' }).href)
}

// The browser coming back online is the best moment to look again, without waiting for a click.
function handleOnline() {
  if (auth.sessionState === 'unverified') auth.retry()
}

// After a page reload the account only arrives once the server confirms the session; only then can a pending notice
// or an unstarted setup be enforced (a login or registration is enforced by the router).
watch(
  () => [auth.isVerified, auth.user?.pending_documents.length, auth.user?.onboarding.status, router.currentRoute.value.name] as const,
  () => {
    if (!auth.isVerified) return

    const gate = router.currentRoute.value.meta.requiresAuth ? requiredGate(auth.user, router.currentRoute.value.name) : null

    if (gate) router.replace({ name: gate })
  },
)

onMounted(() => {
  auth.fetchCurrentUser()
  window.addEventListener('auth:unauthorized', handleUnauthorized)
  window.addEventListener('online', handleOnline)
})

onUnmounted(() => {
  window.removeEventListener('auth:unauthorized', handleUnauthorized)
  window.removeEventListener('online', handleOnline)
})
</script>

<template>
  <div v-if="auth.initializing" class="flex h-screen items-center justify-center gap-2 text-slate-400" role="status">
    <FontAwesomeIcon :icon="icons.loading" :class="ICON_SIZE.md" spin />
    {{ t('common.loading') }}
  </div>
  <!-- A saved session the server could not confirm: nothing protected is drawn until it can. -->
  <ReconnectScreen v-else-if="auth.sessionState === 'unverified'" />
  <AppShell v-else-if="auth.isVerified">
    <RouterView />
  </AppShell>
  <RouterView v-else />
</template>
