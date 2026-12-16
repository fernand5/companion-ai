import { createRouter, createWebHistory } from 'vue-router'

import { useAuthStore } from '@/stores/auth'
import { requiredGate } from '@/utils/gates'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  // A link to a section of a page (the Progress tab's progression recommendations) lands on that section.
  scrollBehavior(to, _from, saved) {
    // (The header stays on screen, so leave room for it.)
    if (to.hash) return { el: to.hash, top: 72, behavior: 'smooth' }

    return saved ?? { top: 0 }
  },
  routes: [
    {
      path: '/login',
      name: 'login',
      component: () => import('@/views/LoginView.vue'),
      meta: { guestOnly: true },
    },
    {
      path: '/register',
      name: 'register',
      component: () => import('@/views/RegisterView.vue'),
      meta: { guestOnly: true },
    },
    {
      path: '/forgot-password',
      name: 'forgot-password',
      component: () => import('@/views/ForgotPasswordView.vue'),
      meta: { guestOnly: true },
    },
    {
      // The link in the email lands here with the token in the URL fragment. Open to anyone: it also has to work on a
      // device that is signed in as somebody else.
      path: '/reset-password',
      name: 'reset-password',
      component: () => import('@/views/ResetPasswordView.vue'),
    },
    {
      // The notices are readable by anyone, signed in or not.
      path: '/legal/:document(terms|privacy|ai_notice)',
      name: 'legal',
      component: () => import('@/views/LegalView.vue'),
    },
    {
      path: '/notices',
      name: 'notices',
      component: () => import('@/views/NoticesView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/onboarding',
      name: 'onboarding',
      component: () => import('@/views/OnboardingView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/',
      name: 'dashboard',
      component: () => import('@/views/DashboardView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/weekly-plan',
      name: 'weekly-plan',
      component: () => import('@/views/WeeklyPlanView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/coach',
      name: 'coach',
      component: () => import('@/views/CoachView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/activity',
      name: 'activity',
      component: () => import('@/views/ActivityView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/progress',
      name: 'progress',
      component: () => import('@/views/ProgressView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/profile',
      name: 'profile',
      component: () => import('@/views/ProfileView.vue'),
      meta: { requiresAuth: true },
    },
  ],
})

router.beforeEach((to) => {
  const auth = useAuthStore()

  if (to.meta.requiresAuth && !auth.isAuthenticated) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  if (to.meta.guestOnly && auth.isAuthenticated) {
    return { name: 'dashboard' }
  }

  // After a login or a registration the account is already loaded, so new notices and the guided setup are enforced
  // here. After a page reload it is enforced once the session has been confirmed (see App.vue).
  const gate = to.meta.requiresAuth ? requiredGate(auth.user, to.name) : null

  if (gate) return { name: gate }

  return true
})

export default router
