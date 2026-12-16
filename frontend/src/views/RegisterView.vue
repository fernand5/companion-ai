<script setup lang="ts">
import { FontAwesomeIcon } from '@fortawesome/vue-fontawesome'
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'

import LanguageSelector from '@/components/LanguageSelector.vue'
import { ICON_SIZE, icons } from '@/constants/icons'
import * as legalService from '@/services/legal'
import { useAuthStore } from '@/stores/auth'
import type { LegalDocumentInfo } from '@/types'
import { describeError, errorState, type ErrorState } from '@/utils/errors'

const auth = useAuthStore()
const router = useRouter()
const { t } = useI18n()

const name = ref('')
const email = ref('')
const password = ref('')
const passwordConfirmation = ref('')
const failure = ref<ErrorState | null>(null)
const error = computed(() => (failure.value ? describeError(failure.value) : null))
const submitting = ref(false)

// Adults only, and the notices as they are right now: what is accepted is the version that was shown.
const adult = ref(false)
const birthYear = ref<number | null>(null)
const accepted = ref(false)
const documents = ref<LegalDocumentInfo[]>([])
const noticesFailed = ref(false)
const maxBirthYear = new Date().getFullYear() - 18
const canSubmit = computed(() => adult.value && accepted.value && birthYear.value !== null && documents.value.length > 0)
const anyDraft = computed(() => documents.value.some((d) => d.draft))

async function loadNotices() {
  noticesFailed.value = false

  try {
    documents.value = (await legalService.fetchLegalIndex()).filter((d) => d.required_at_registration)
  } catch {
    noticesFailed.value = true
  }
}

onMounted(loadNotices)

function noticeHref(document: string) {
  return router.resolve({ name: 'legal', params: { document } }).href
}

async function handleSubmit() {
  // The button is disabled until these hold; a submit by any other route (Enter) must not get around that.
  if (!canSubmit.value) return

  failure.value = null
  submitting.value = true

  try {
    await auth.register({
      name: name.value,
      email: email.value,
      password: password.value,
      password_confirmation: passwordConfirmation.value,
      adult_confirmation: adult.value,
      birth_year: birthYear.value as number,
      accepted_documents: Object.fromEntries(documents.value.map((d) => [d.document, d.version])),
    })
    router.push('/')
  } catch (e: unknown) {
    failure.value = errorState(e, 'registerFailed')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center bg-slate-50 px-4">
    <div class="w-full max-w-sm rounded-2xl bg-white p-8 shadow-sm">
      <h1 class="text-xl font-semibold text-slate-900">{{ t('auth.register.title') }}</h1>
      <p class="mt-1 text-sm text-slate-500">{{ t('auth.register.subtitle') }}</p>

      <form class="mt-6 space-y-4" @submit.prevent="handleSubmit">
        <div>
          <label class="block text-sm font-medium text-slate-700" for="name">{{ t('auth.register.name') }}</label>
          <input
            id="name"
            v-model="name"
            type="text"
            required
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>
        <div>
          <label class="block text-sm font-medium text-slate-700" for="email">{{ t('auth.register.email') }}</label>
          <input
            id="email"
            v-model="email"
            type="email"
            required
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>
        <div>
          <label class="block text-sm font-medium text-slate-700" for="password">{{ t('auth.register.password') }}</label>
          <input
            id="password"
            v-model="password"
            type="password"
            required
            minlength="8"
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>
        <div>
          <label class="block text-sm font-medium text-slate-700" for="password_confirmation">
            {{ t('auth.register.confirmPassword') }}
          </label>
          <input
            id="password_confirmation"
            v-model="passwordConfirmation"
            type="password"
            required
            class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
          />
        </div>

        <LanguageSelector scope="register" />

        <div class="space-y-3 rounded-lg border border-slate-200 p-3">
          <div>
            <label class="block text-sm font-medium text-slate-700" for="birth_year">{{ t('account.register.birthYear') }}</label>
            <input
              id="birth_year"
              v-model.number="birthYear"
              type="number"
              inputmode="numeric"
              required
              min="1900"
              :max="maxBirthYear"
              autocomplete="bday-year"
              class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"
            />
            <p class="mt-1 text-xs text-slate-500">{{ t('account.register.birthYearHint') }}</p>
          </div>

          <label class="flex min-h-11 items-start gap-3 text-sm text-slate-700">
            <input v-model="adult" type="checkbox" class="mt-1 h-5 w-5 shrink-0" data-testid="register-adult" />
            <span>{{ t('account.register.adult') }}</span>
          </label>

          <label class="flex min-h-11 items-start gap-3 text-sm text-slate-700">
            <input v-model="accepted" type="checkbox" class="mt-1 h-5 w-5 shrink-0" data-testid="register-notices" />
            <i18n-t keypath="account.register.notices" tag="span">
              <template #terms>
                <a :href="noticeHref('terms')" target="_blank" rel="noopener" class="font-medium text-brand-700 underline">{{ t('account.legal.documents.terms') }}</a>
              </template>
              <template #privacy>
                <a :href="noticeHref('privacy')" target="_blank" rel="noopener" class="font-medium text-brand-700 underline">{{ t('account.legal.documents.privacy') }}</a>
              </template>
              <template #ai>
                <a :href="noticeHref('ai_notice')" target="_blank" rel="noopener" class="font-medium text-brand-700 underline">{{ t('account.legal.documents.ai_notice') }}</a>
              </template>
            </i18n-t>
          </label>
          <p v-if="anyDraft" class="text-xs text-amber-800">{{ t('account.register.draftNote') }}</p>
          <p v-if="noticesFailed" class="flex items-center gap-2 text-sm text-red-600" role="alert">
            {{ t('account.register.noticesFailed') }}
            <button type="button" class="min-h-11 font-medium underline" @click="loadNotices">{{ t('common.tryAgain') }}</button>
          </p>
        </div>

        <p v-if="error" class="flex items-center gap-1.5 text-sm text-red-600" role="alert">
          <FontAwesomeIcon :icon="icons.warning" :class="ICON_SIZE.sm" />
          {{ error }}
        </p>

        <button
          type="submit"
          :disabled="submitting || !canSubmit"
          class="flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 disabled:opacity-60"
        >
          <FontAwesomeIcon v-if="submitting" :icon="icons.loading" :class="ICON_SIZE.sm" spin />
          {{ submitting ? t('auth.register.submitting') : t('auth.register.submit') }}
        </button>
      </form>

      <p class="mt-4 text-center text-sm text-slate-500">
        {{ t('auth.register.haveAccount') }}
        <RouterLink :to="{ name: 'login' }" class="font-medium text-brand-600">{{ t('auth.register.login') }}</RouterLink>
      </p>
    </div>
  </div>
</template>
