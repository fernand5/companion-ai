<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'

import ErrorNotice from '@/components/ErrorNotice.vue'
import MarkdownText from '@/components/MarkdownText.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import { currentLocale } from '@/i18n'
import * as legalService from '@/services/legal'
import type { LegalDocumentKey, LegalDocumentText } from '@/types'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

/** One notice, readable by anyone. The text and its version come from the server, in the language on screen. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const document = computed(() => route.params.document as LegalDocumentKey)
const text = ref<LegalDocumentText | null>(null)
const loading = ref(false)
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))

async function load() {
  loading.value = true
  failure.value = null

  try {
    text.value = await legalService.fetchLegalDocument(document.value)
  } catch (e: unknown) {
    failure.value = errorState(e, 'legalLoad')
  } finally {
    loading.value = false
  }
}

// Again when the notice or the language changes: the words follow the language on screen.
watch([document, () => currentLocale()], load, { immediate: true })

function back() {
  if (window.history.length > 1) router.back()
  else router.push('/')
}
</script>

<template>
  <div class="mx-auto min-h-screen max-w-2xl space-y-4 bg-slate-50 p-4 sm:p-6">
    <button type="button" class="min-h-11 text-sm font-medium text-brand-600" @click="back">{{ t('account.legal.back') }}</button>

    <h1 class="text-xl font-semibold text-slate-900">{{ t(`account.legal.documents.${document}`) }}</h1>

    <p v-if="loading" class="flex items-center gap-2 text-slate-400" role="status">
      <FontAwesomeIcon :icon="icons.loading" :class="ICON_SIZE.md" spin />
      {{ t('account.legal.loading') }}
    </p>

    <ErrorNotice v-else-if="error" :message="error" :on-retry="load" />

    <article v-else-if="text" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4" data-testid="legal-text">
      <p v-if="text.draft" class="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="note" data-testid="legal-draft">
        <FontAwesomeIcon :icon="icons.warning" :class="[ICON_SIZE.sm, 'mt-0.5 shrink-0']" />
        {{ t('account.legal.draft') }}
      </p>
      <p class="text-xs text-slate-500">{{ t('account.legal.version', { version: text.version }) }}</p>
      <MarkdownText :source="text.text" />
    </article>
  </div>
</template>
