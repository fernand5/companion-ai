<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

import ConfirmAction from '@/components/ConfirmAction.vue'
import ErrorNotice from '@/components/ErrorNotice.vue'
import { formatDateOnly } from '@/i18n/format'
import * as authService from '@/services/auth'
import * as legalService from '@/services/legal'
import { useAuthStore } from '@/stores/auth'
import type { ConsentSummary } from '@/types'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

/**
 * Who the account is, which notices it accepted (and which version), and permanent deletion. Deletion is separate
 * from removing a workout: that keeps a record and can be restored; this removes the account and cannot be undone.
 * It is offered only when this deployment allows it, needs the password, and a final explicit confirmation.
 */
const { t } = useI18n()
const auth = useAuthStore()

const consents = ref<ConsentSummary | null>(null)
const consentFailure = ref<ErrorState | null>(null)
const consentError = computed(() => (consentFailure.value ? describeError(consentFailure.value) : null))

async function loadConsents() {
  consentFailure.value = null

  try {
    consents.value = await legalService.fetchConsents()
  } catch (e: unknown) {
    consentFailure.value = errorState(e, 'legalLoad')
  }
}

onMounted(loadConsents)

const deletion = computed(() => {
  if (auth.user?.features.account_deletion) return 'available'

  return auth.user?.ai_access.reason === 'restricted' ? 'restricted' : 'unavailable'
})

const starting = ref(false)
const asking = ref(false)
const password = ref('')
const understood = ref(false)
const deleting = ref(false)
const deleted = ref(false)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))

function cancel() {
  starting.value = false
  asking.value = false
  password.value = ''
  understood.value = false
  failure.value = null
}

async function erase() {
  failure.value = null
  deleting.value = true

  try {
    await authService.deleteAccount({ password: password.value, confirm: true })
    deleted.value = true
    auth.clearSession()
  } catch (e: unknown) {
    // Nothing was deleted. Back to the form with the reason (a wrong password, or deletion off) from the server.
    failure.value = errorState(e, 'deleteFailed')
    asking.value = false
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-4" aria-labelledby="account-heading" data-testid="account-section">
    <h2 id="account-heading" class="text-base font-semibold text-slate-900">{{ t('account.account.title') }}</h2>

    <p v-if="deleted" class="rounded-lg bg-brand-50 p-3 text-sm text-slate-700" role="status" data-testid="deleted">
      {{ t('account.account.deleted') }}
      <RouterLink :to="{ name: 'register' }" class="ml-1 inline-flex min-h-11 items-center font-medium text-brand-700 underline">{{ t('auth.login.register') }}</RouterLink>
    </p>

    <template v-else>
      <dl class="text-sm">
        <dt class="text-slate-500">{{ t('account.account.email') }}</dt>
        <dd class="font-medium text-slate-900" data-testid="account-email">{{ auth.user?.email }}</dd>
      </dl>

      <div>
        <h3 class="text-sm font-medium text-slate-700">{{ t('account.account.notices') }}</h3>
        <ErrorNotice v-if="consentError" :message="consentError" :on-retry="loadConsents" />
        <ul v-else-if="consents" class="mt-1 space-y-1 text-sm" data-testid="accepted-notices">
          <li v-for="doc in consents.current" :key="doc.document" class="flex flex-wrap items-center gap-x-2">
            <RouterLink :to="{ name: 'legal', params: { document: doc.document } }" class="inline-flex min-h-11 items-center font-medium text-brand-700 underline">
              {{ t('account.account.noticeLine', { document: t(`account.legal.documents.${doc.document}`), version: doc.version }) }}
            </RouterLink>
            <span v-if="doc.draft" class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-900">{{ t('account.account.draftTag') }}</span>
            <span class="text-xs text-slate-500">
              {{ doc.accepted_at ? t('account.account.acceptedOn', { date: formatDateOnly(doc.accepted_at.slice(0, 10), { dateStyle: 'medium' }) }) : t('account.account.notAccepted') }}
            </span>
          </li>
        </ul>
      </div>

      <RouterLink :to="{ name: 'onboarding' }" class="inline-flex min-h-11 items-center text-sm font-medium text-brand-700 underline">
        {{ t('account.onboarding.continueSetup') }}
      </RouterLink>

      <div class="space-y-2 border-t border-slate-100 pt-4">
        <h3 class="text-sm font-semibold text-red-700">{{ t('account.account.deleteTitle') }}</h3>

        <p v-if="deletion === 'unavailable'" class="text-sm text-slate-600" data-testid="delete-unavailable">{{ t('account.account.deleteUnavailable') }}</p>
        <p v-else-if="deletion === 'restricted'" class="text-sm text-slate-600" data-testid="delete-restricted">{{ t('account.account.deleteRestricted') }}</p>

        <template v-else>
          <p class="text-sm text-slate-600">{{ t('account.account.deleteWarning') }}</p>

          <button v-if="!starting" type="button" class="min-h-11 rounded-lg border border-red-300 px-4 py-2 text-sm font-medium text-red-700" data-testid="delete-start" @click="starting = true">
            {{ t('account.account.deleteStart') }}
          </button>

          <div v-else-if="!asking" class="space-y-3">
            <label class="block text-sm text-slate-700">
              {{ t('account.account.deletePassword') }}
              <input v-model="password" type="password" autocomplete="current-password" class="mt-1 block min-h-11 w-full rounded-lg border border-slate-300 px-3 py-2" data-testid="delete-password" />
            </label>
            <label class="flex min-h-11 items-center gap-3 text-sm text-slate-700">
              <input v-model="understood" type="checkbox" class="h-5 w-5" data-testid="delete-understood" />
              {{ t('account.account.deleteConfirm') }}
            </label>
            <ErrorNotice v-if="error" :message="error" />
            <div class="flex flex-wrap gap-2">
              <button type="button" :disabled="!password || !understood" class="min-h-11 rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60" data-testid="delete-continue" @click="asking = true">
                {{ t('account.account.deleteStart') }}
              </button>
              <button type="button" class="min-h-11 rounded-lg border border-slate-300 px-4 py-2 text-sm" data-testid="delete-cancel" @click="cancel">{{ t('account.account.cancel') }}</button>
            </div>
          </div>

          <ConfirmAction
            v-else
            :question="t('account.account.deleteQuestion')"
            :confirm-label="deleting ? t('account.account.deleting') : t('account.account.deleteSubmit')"
            :cancel-label="t('account.account.cancel')"
            :busy="deleting"
            danger
            @confirm="erase"
            @cancel="cancel"
          />
        </template>
      </div>
    </template>
  </section>
</template>
