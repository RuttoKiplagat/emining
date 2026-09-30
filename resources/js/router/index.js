import { createRouter, createWebHistory } from 'vue-router';

// Layouts
const AuthLayout = () => import('@/layouts/AuthLayout.vue');
const DashboardLayout = () => import('@/layouts/DashboardLayout.vue');

// Auth Views
const Login = () => import('@/views/auth/Login.vue');
const ForgotPassword = () => import('@/views/auth/ForgotPassword.vue');
const ResetPassword = () => import('@/views/auth/ResetPassword.vue');
const ChangePassword = () => import('@/views/auth/ChangePassword.vue');

// Main Views
const Dashboard = () => import('@/views/Dashboard.vue');

// Error Views
const NotFound = () => import('@/views/errors/NotFound.vue');
const Forbidden = () => import('@/views/errors/Forbidden.vue');
const ServerError = () => import('@/views/errors/ServerError.vue');

import adminRoutes from './routes/admin';

const routes = [
  {
    path: '/',
    redirect: '/dashboard'
  },
  // Auth Routes
  {
    path: '/',
    component: AuthLayout,
    meta: { guestOnly: true },
    children: [
      {
        path: 'login',
        name: 'Login',
        component: Login,
        meta: { title: 'Sign In' }
      },
      {
        path: 'forgot-password',
        name: 'ForgotPassword',
        component: ForgotPassword,
        meta: { title: 'Forgot Password' }
      },
      {
        path: 'reset-password',
        name: 'ResetPassword',
        component: ResetPassword,
        meta: { title: 'Reset Password' }
      }
    ]
  },
  // Authenticated Routes
  {
    path: '/',
    component: DashboardLayout,
    meta: { requiresAuth: true },
    children: [
      {
        path: 'dashboard',
        name: 'Dashboard',
        component: Dashboard,
        meta: { title: 'Dashboard' }
      },
      {
        path: 'change-password',
        name: 'ChangePassword',
        component: ChangePassword,
        meta: { title: 'Change Password' }
      },
      // Error pages inside dashboard
      {
        path: '403',
        name: 'Forbidden',
        component: Forbidden,
        meta: { title: 'Access Denied' }
      },
      {
        path: '500',
        name: 'ServerError',
        component: ServerError,
        meta: { title: 'Server Error' }
      },
      ...adminRoutes
    ]
  },
  // Catch all 404
  {
    path: '/:pathMatch(.*)*',
    name: 'NotFound',
    component: NotFound,
    meta: { title: 'Page Not Found' }
  }
];

const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior(to, from, savedPosition) {
    if (savedPosition) {
      return savedPosition;
    } else {
      return { top: 0 };
    }
  }
});

// Navigation Guards
router.beforeEach(async (to, from, next) => {
  const { useAuthStore } = await import('@/stores/auth');
  const authStore = useAuthStore();

  // Set page title
  const baseTitle = 'Emining AMS';
  document.title = to.meta.title ? `${to.meta.title} | ${baseTitle}` : baseTitle;

  // Initialize auth state on first load
  if (!authStore.isInitialized) {
    await authStore.fetchUser();
  }

  const requiresAuth = to.matched.some(record => record.meta.requiresAuth);
  const guestOnly = to.matched.some(record => record.meta.guestOnly);

  if (requiresAuth && !authStore.isAuthenticated) {
    next({ name: 'Login', query: { redirect: to.fullPath } });
  } else if (guestOnly && authStore.isAuthenticated) {
    next({ name: 'Dashboard' });
  } else {
    next();
  }
});

export default router;
