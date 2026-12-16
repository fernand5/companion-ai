<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import ErrorNotice from '@/components/ErrorNotice.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import * as authService from '@/services/auth'
import * as legalService from '@/services/legal'
import { useAuthStore } from '@/stores/auth'
import type { LegalDocumentInfo } from '@/types'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

/** New or changed notices, before anything else. The versions accepted are the ones the server lists right now. */
const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()

const documents = ref<LegalDocumentInfo[]>([])
const agreed = ref(false)
const submitting = ref(false)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))

const pending = computed(() => documents.value.filter((d) => auth.user?.pending_documents.includes(d.document)))

async function load() {
  failure.value = null

  try {
    documents.value = await legalService.fetchLegalIndex()
  } catch (e: unknown) {
    failure.value = errorState(e, 'legalLoad')
  }
}

onMounted(load)

async function submit() {
  failure.value = null
  submitting.value = true

  try {
    await legalService.acceptDocuments(Object.fromEntries(pending.value.map((d) => [d.document, d.version])))
    auth.updateUser(await authService.me())
    router.push('/')
  } catch (e: unknown) {
    failure.value = errorState(e, 'consentSave')
  } finally {
    submitting.value = false
  }
}

async function signOut() {
  await auth.logout()
  window.location.assign(router.resolve({ name: 'login' }).href)
}
</script>

<template>
  <div class="mx-auto min-h-screen max-w-md space-y-4 bg-slate-50 p-4 sm:p-6">
    <h1 class="text-xl font-semibold text-slate-900">{{ t('account.notices.title') }}</h1>
    <p class="text-sm text-slate-600">{{ t('account.notices.intro') }}</p>

    <ul class="space-y-2" data-testid="pending-notices">
      <li v-for="doc in pending" :key="doc.document">
        <RouterLink
          :to="{ name: 'legal', params: { document: doc.document } }"
          class="flex min-h-11 items-center justify-between rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-brand-700"
        >
          {{ t('account.notices.read', { document: t(`account.legal.documents.${doc.document}`) }) }}
          <span v-if="doc.draft" class="ml-2 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-900">{{ t('account.account.draftTag') }}</span>
        </RouterLink>
      </li>
    </ul>

    <label class="flex min-h-11 items-start gap-3 text-sm text-slate-700">
      <input v-model="agreed" type="checkbox" class="mt-1 h-5 w-5 shrink-0" data-testid="notices-agree" />
      <span>{{ t('account.notices.accept') }}</span>
    </label>

    <ErrorNotice v-if="error" :message="error" />

    <button
      type="button"
      :disabled="!agreed || submitting || pending.length === 0"
      class="flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60"
      data-testid="notices-submit"
      @click="submit"
    >
      <FontAwesomeIcon v-if="submitting" :icon="icons.loading" :class="ICON_SIZE.sm" spin />
      {{ submitting ? t('account.notices.submitting') : t('account.notices.submit') }}
    </button>

    <button type="button" class="min-h-11 w-full text-sm text-slate-500" @click="signOut">{{ t('account.notices.signOut') }}</button>
  </div>
</template>
