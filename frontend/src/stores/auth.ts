import { computed, ref } from 'vue'
import { defineStore } from 'pinia'

import { applyLocale, currentLocale, isSupportedLocale } from '@/i18n'
import * as authService from '@/services/auth'
import type { User } from '@/types'
import { classifyApiFailure, isRetryable, type ApiFailure, type ApiFailureKind } from '@/utils/apiFailure'

/**
 * restoring   : a saved token exists and the server has not answered yet.
 * verified    : the server confirmed the session (this is the only state that shows the application).
 * unverified  : the server could not be asked (offline, timeout, 429, 5xx). The token is kept; nothing protected is shown.
 * signed_out  : no token, or the server said 401.
 */
export type SessionState = 'restoring' | 'verified' | 'unverified' | 'signed_out'

/** Waits before each automatic attempt when a saved session is checked on page load. */
export const RESTORE_DELAYS_MS = [0, 1500, 4000]
/** A server that asks to wait longer than this is not waited for automatically: the person can retry. */
const MAX_AUTOMATIC_WAIT_MS = 10_000

const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms))

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const token = ref<string | null>(localStorage.getItem('auth_token'))
  const initializing = ref(true)
  const sessionState = ref<SessionState>(token.value ? 'restoring' : 'signed_out')
  /** Why the session could not be checked, while `unverified`. */
  const reconnectReason = ref<ApiFailureKind | null>(null)
  const checking = ref(false)

  /** A token is held. This alone never means the server accepts it: see `isVerified`. */
  const isAuthenticated = computed(() => !!token.value)
  /** The server confirmed the session in this page load. Protected screens render only when this is true. */
  const isVerified = computed(() => sessionState.value === 'verified' && user.value !== null)

  /**
   * The signed-in user's saved language decides what is shown. It replaces whatever a guest picked on
   * the sign-in screen, and nothing the guest picked is ever written back over it.
   */
  function adoptSavedLocale(account: User) {
    if (isSupportedLocale(account.locale)) applyLocale(account.locale)
  }

  function setSession(newUser: User, newToken: string) {
    user.value = newUser
    adoptSavedLocale(newUser)
    token.value = newToken
    localStorage.setItem('auth_token', newToken)
    sessionState.value = 'verified'
    reconnectReason.value = null
  }

  function clearSession() {
    user.value = null
    token.value = null
    localStorage.removeItem('auth_token')
    sessionState.value = 'signed_out'
    reconnectReason.value = null
  }

  /** Replaces the loaded account with a newer copy the server sent (after accepting notices, setup, and so on). */
  function updateUser(account: User) {
    user.value = account
  }

  async function register(payload: Parameters<typeof authService.register>[0]) {
    // Registration is the one place a guest's language choice becomes the account's language.
    const response = await authService.register({ ...payload, locale: currentLocale() })
    setSession(response.user, response.token)
  }

  async function login(payload: { email: string; password: string }) {
    const response = await authService.login(payload)
    setSession(response.user, response.token)
  }

  async function logout() {
    try {
      await authService.logout()
    } finally {
      clearSession()
    }
  }

  /**
   * Leaving from the reconnect screen. The server may be the very thing that is down, so the request to revoke the
   * token is only attempted; this device forgets the token either way. If the server could not be told, the token
   * stays valid there until it is next used or revoked, which the screen says plainly.
   */
  async function signOutHere() {
    try {
      await authService.logout()
    } catch {
      // Unreachable: the local sign-out below is what matters on this device.
    } finally {
      clearSession()
    }
  }

  /**
   * Asks the server who the saved token belongs to. Only a 401 ends the session. Anything else (no network, a slow or
   * sleeping server, 429, 5xx) leaves the token alone and the state `unverified`, and shows nothing protected.
   */
  async function verifySession(delays: number[]) {
    checking.value = true

    try {
      for (let i = 0; i < delays.length; i++) {
        if (delays[i] > 0) await sleep(delays[i])

        let failure: ApiFailure

        try {
          const account = await authService.me()
          user.value = account
          adoptSavedLocale(account)
          sessionState.value = 'verified'
          reconnectReason.value = null

          return
        } catch (e: unknown) {
          failure = classifyApiFailure(e)
        }

        if (failure.kind === 'unauthorized') {
          clearSession()

          return
        }

        reconnectReason.value = failure.kind
        sessionState.value = 'unverified'

        if (!isRetryable(failure) || i === delays.length - 1) return

        // When the server named a wait, honour it (within reason) instead of the next fixed pause.
        if (failure.retryAfter !== null) delays[i + 1] = Math.min(failure.retryAfter * 1000, MAX_AUTOMATIC_WAIT_MS)
      }
    } finally {
      checking.value = false
      initializing.value = false
    }
  }

  /** On page load. */
  async function fetchCurrentUser() {
    if (!token.value) {
      sessionState.value = 'signed_out'
      initializing.value = false

      return
    }

    sessionState.value = 'restoring'
    await verifySession([...RESTORE_DELAYS_MS])
  }

  /** The person pressed "Try again" (or the browser came back online). One attempt. */
  async function retry() {
    if (!token.value || checking.value) return

    await verifySession([0])
  }

  return {
    user,
    token,
    initializing,
    sessionState,
    reconnectReason,
    checking,
    isAuthenticated,
    isVerified,
    register,
    login,
    logout,
    signOutHere,
    clearSession,
    updateUser,
    fetchCurrentUser,
    retry,
  }
})
