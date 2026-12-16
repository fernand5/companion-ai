export const auth = {
  login: {
    pageTitle: 'Log in',
    title: 'Welcome back',
    subtitle: 'Log in to keep training with your coach.',
    email: 'Email',
    password: 'Password',
    submit: 'Log in',
    submitting: 'Logging in…',
    noAccount: 'No account?',
    forgot: 'Forgot your password?',
    register: 'Register',
  },
  register: {
    pageTitle: 'Register',
    title: 'Create your account',
    subtitle: 'Start training with your adaptive AI coach.',
    name: 'Name',
    email: 'Email',
    password: 'Password',
    confirmPassword: 'Confirm password',
    submit: 'Register',
    submitting: 'Creating account…',
    haveAccount: 'Already have an account?',
    login: 'Log in',
  },
}

export type Auth = typeof auth
