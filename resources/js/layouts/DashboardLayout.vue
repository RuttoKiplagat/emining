<template>
  <div class="h-screen flex overflow-hidden bg-gray-50 font-sans">
    
    <!-- Mobile sidebar overlay -->
    <div 
      v-if="isMobileMenuOpen" 
      class="fixed inset-0 z-40 bg-gray-900 bg-opacity-50 transition-opacity lg:hidden"
      @click="isMobileMenuOpen = false"
    ></div>

    <!-- Sidebar -->
    <aside 
      :class="[
        isMobileMenuOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0',
        isSidebarCollapsed ? 'lg:w-20' : 'lg:w-72',
        'fixed inset-y-0 left-0 z-50 w-72 bg-gray-900 text-white transition-all duration-300 ease-in-out flex flex-col shadow-xl'
      ]"
    >
      <!-- Sidebar Header / Logo -->
      <div class="h-16 flex items-center justify-between px-4 bg-gray-950">
        <div class="flex items-center gap-3 overflow-hidden">
          <div class="w-10 h-10 bg-indigo-600 rounded-lg flex items-center justify-center text-white font-bold text-xl shrink-0 shadow-sm">
            E
          </div>
          <span v-if="!isSidebarCollapsed" class="font-bold text-lg tracking-wide whitespace-nowrap transition-opacity duration-300">
            Emining AMS
          </span>
        </div>
        <!-- Close button for mobile -->
        <button class="lg:hidden p-1 text-gray-400 hover:text-white" @click="isMobileMenuOpen = false">
          <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
        </button>
      </div>

      <!-- Navigation -->
      <div class="flex-1 overflow-y-auto py-4 custom-scrollbar">
        <nav class="px-3 space-y-1">
          <template v-for="(item, index) in navItems" :key="index">
            <router-link
              :to="item.to"
              class="group flex items-center px-3 py-2.5 text-sm font-medium rounded-lg transition-colors relative"
              :class="[
                $route.path === item.to || $route.path.startsWith(item.to + '/') 
                  ? 'bg-indigo-600 text-white shadow-md' 
                  : 'text-gray-300 hover:bg-gray-800 hover:text-white'
              ]"
              :title="isSidebarCollapsed ? item.label : ''"
            >
              <!-- Icon -->
              <span class="shrink-0" :class="isSidebarCollapsed ? 'mx-auto' : 'mr-3'" v-html="item.icon"></span>
              
              <!-- Label -->
              <span v-if="!isSidebarCollapsed" class="truncate">{{ item.label }}</span>
              
              <!-- Badge -->
              <span v-if="item.badge && !isSidebarCollapsed" class="ml-auto inline-block py-0.5 px-2 text-xs font-semibold rounded-full bg-red-500 text-white">
                {{ item.badge }}
              </span>
            </router-link>
          </template>
        </nav>
      </div>

      <!-- User Info & Footer -->
      <div class="p-4 bg-gray-950 border-t border-gray-800">
        <div class="flex items-center" :class="isSidebarCollapsed ? 'justify-center' : 'justify-between'">
          <div class="flex items-center overflow-hidden" :class="{ 'hidden': isSidebarCollapsed }">
            <div class="h-9 w-9 rounded-full bg-indigo-500 flex items-center justify-center text-white font-bold shrink-0">
              {{ userInitials }}
            </div>
            <div class="ml-3 min-w-0">
              <p class="text-sm font-medium text-white truncate">{{ auth.userName }}</p>
              <p class="text-xs text-gray-400 truncate">{{ userRoleLabel }}</p>
            </div>
          </div>
          <button 
            @click="handleLogout" 
            class="p-2 rounded-lg text-gray-400 hover:text-white hover:bg-gray-800 transition-colors"
            :title="'Logout'"
          >
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
          </button>
        </div>
      </div>
    </aside>

    <!-- Main Content -->
    <div class="flex-1 flex flex-col min-w-0 overflow-hidden lg:pl-72 transition-all duration-300" :class="{ 'lg:pl-20': isSidebarCollapsed }">
      
      <!-- Topbar -->
      <header class="h-16 bg-white shadow-sm border-b border-gray-100 flex items-center justify-between px-4 sm:px-6 lg:px-8 z-10 shrink-0">
        <div class="flex items-center">
          <!-- Mobile Menu Toggle -->
          <button 
            @click="isMobileMenuOpen = true" 
            class="lg:hidden p-2 -ml-2 mr-2 text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded-md"
          >
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
          </button>
          
          <!-- Desktop Sidebar Toggle -->
          <button 
            @click="isSidebarCollapsed = !isSidebarCollapsed" 
            class="hidden lg:block p-2 -ml-2 mr-4 text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded-md transition-colors"
          >
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h7"></path></svg>
          </button>

          <!-- Breadcrumbs / Page Title -->
          <div class="flex flex-col">
            <h1 class="text-lg font-semibold text-gray-900">{{ $route.meta.title || 'Dashboard' }}</h1>
            <nav class="hidden sm:flex" aria-label="Breadcrumb">
              <ol class="flex items-center space-x-1 text-sm text-gray-500">
                <li><router-link to="/dashboard" class="hover:text-indigo-600">Home</router-link></li>
                <li v-if="$route.path !== '/dashboard'" class="flex items-center">
                  <svg class="w-4 h-4 text-gray-400 mx-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                  <span>{{ $route.meta.title }}</span>
                </li>
              </ol>
            </nav>
          </div>
        </div>

        <div class="flex items-center gap-4">
          <!-- Notifications -->
          <button class="p-2 text-gray-400 hover:text-gray-500 relative transition-colors rounded-full hover:bg-gray-100">
            <span class="absolute top-1.5 right-1.5 block h-2 w-2 rounded-full bg-red-500 ring-2 ring-white"></span>
            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path></svg>
          </button>

          <!-- Profile Dropdown (Static for now) -->
          <div class="relative">
            <button class="flex items-center max-w-xs rounded-full focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
              <img class="h-8 w-8 rounded-full object-cover border border-gray-200" :src="`https://ui-avatars.com/api/?name=${encodeURIComponent(auth.userName)}&background=6366f1&color=fff`" :alt="auth.userName">
            </button>
          </div>
        </div>
      </header>

      <!-- Main Content Area -->
      <main class="flex-1 relative overflow-y-auto bg-gray-50 p-4 sm:p-6 lg:p-8">
        <router-view v-slot="{ Component }">
          <transition name="fade-slide" mode="out-in">
            <component :is="Component" />
          </transition>
        </router-view>
      </main>

    </div>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { ROLES } from '@/utils/permissions';

const router = useRouter();
const auth = useAuthStore();

const isMobileMenuOpen = ref(false);
const isSidebarCollapsed = ref(false);

const userInitials = computed(() => {
  const name = auth.userName;
  if (!name) return '?';
  return name.split(' ').map(w => w[0]).join('').toUpperCase().slice(0, 2);
});

const roleLabelMap = {
  [ROLES.SUPER_ADMIN]: 'Super Administrator',
  [ROLES.ADMIN]: 'Administrator',
  [ROLES.REGISTRAR]: 'Registrar',
  [ROLES.ADMISSIONS_OFFICER]: 'Admissions Officer',
  [ROLES.FINANCE_OFFICER]: 'Finance Officer',
  [ROLES.TEACHER]: 'Teacher',
  [ROLES.STUDENT]: 'Student',
};

const userRoleLabel = computed(() => roleLabelMap[auth.primaryRole] || 'User');

const handleLogout = async () => {
  await auth.logout();
  router.push('/login');
};

// SVG icons
const icons = {
  dashboard: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"></path></svg>',
  users: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>',
  student: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z"></path></svg>',
  book: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>',
  department: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>',
  calendar: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>',
  clipboard: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path></svg>',
  check: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>',
  settings: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>',
  finance: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>',
  reports: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>',
  shield: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>',
  admission: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"></path></svg>',
  exam: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>',
  clock: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>',
  audit: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>',
  notification: '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path></svg>',
};

// Generate nav items based on authenticated user's role
const navItems = computed(() => {
  const role = auth.primaryRole;
  const items = [{ label: 'Dashboard', to: '/dashboard', icon: icons.dashboard }];

  if (role === ROLES.STUDENT) {
    items.push(
      { label: 'My Profile', to: '/my-profile', icon: icons.users },
      { label: 'My Units', to: '/my-units', icon: icons.book },
      { label: 'Unit Registration', to: '/unit-registration', icon: icons.clipboard },
      { label: 'Attendance', to: '/my-attendance', icon: icons.check },
      { label: 'Coursework', to: '/my-coursework', icon: icons.exam },
      { label: 'Results', to: '/my-results', icon: icons.reports },
      { label: 'Fees', to: '/my-fees', icon: icons.finance },
      { label: 'Timetable', to: '/timetable', icon: icons.clock },
    );
  } else if (role === ROLES.TEACHER) {
    items.push(
      { label: 'My Classes', to: '/my-classes', icon: icons.department },
      { label: 'My Units', to: '/my-units', icon: icons.book },
      { label: 'Students', to: '/students', icon: icons.users },
      { label: 'Attendance', to: '/attendance', icon: icons.check },
      { label: 'Assessments', to: '/assessments', icon: icons.clipboard },
      { label: 'Examinations', to: '/examinations', icon: icons.exam },
      { label: 'Timetable', to: '/timetable', icon: icons.clock },
      { label: 'Reports', to: '/reports', icon: icons.reports },
    );
  } else if (role === ROLES.FINANCE_OFFICER) {
    items.push(
      { label: 'Students', to: '/students', icon: icons.users },
      { label: 'Fee Structures', to: '/fee-structures', icon: icons.finance },
      { label: 'Student Accounts', to: '/student-accounts', icon: icons.finance },
      { label: 'Payments', to: '/payments', icon: icons.finance },
      { label: 'Receipts', to: '/receipts', icon: icons.finance },
      { label: 'Reports', to: '/reports', icon: icons.reports },
    );
  } else if (role === ROLES.REGISTRAR) {
    items.push(
      { label: 'Students', to: '/students', icon: icons.users },
      { label: 'Admissions', to: '/admissions', icon: icons.admission },
      { label: 'Programs', to: '/programs', icon: icons.student },
      { label: 'Units', to: '/units', icon: icons.book },
      { label: 'Classes', to: '/classes', icon: icons.department },
      { label: 'Registrations', to: '/registrations', icon: icons.clipboard },
      { label: 'Examinations', to: '/examinations', icon: icons.exam },
      { label: 'Results', to: '/results', icon: icons.reports },
      { label: 'Reports', to: '/reports', icon: icons.reports },
    );
  } else if (role === ROLES.ADMISSIONS_OFFICER) {
    items.push(
      { label: 'Admissions', to: '/admissions', icon: icons.admission },
      { label: 'Applications', to: '/applications', icon: icons.clipboard },
      { label: 'Students', to: '/students', icon: icons.users },
      { label: 'Reports', to: '/reports', icon: icons.reports },
    );
  } else {
    // Admin / Super Admin
    items.push(
      { label: 'Users', to: '/users', icon: icons.users },
      { label: 'Roles', to: '/roles', icon: icons.shield },
      { label: 'Students', to: '/students', icon: icons.student },
      { label: 'Staff', to: '/staff', icon: icons.users },
      { label: 'Departments', to: '/departments', icon: icons.department },
      { label: 'Programs', to: '/programs', icon: icons.book },
      { label: 'Units', to: '/units', icon: icons.book },
      { label: 'Academic Years', to: '/academic-years', icon: icons.calendar },
      { label: 'Finance', to: '/finance', icon: icons.finance },
      { label: 'Reports', to: '/reports', icon: icons.reports },
      { label: 'Audit Logs', to: '/audit-logs', icon: icons.audit },
      { label: 'Settings', to: '/settings', icon: icons.settings },
    );
  }

  return items;
});

</script>

<style scoped>
/* Custom scrollbar for sidebar */
.custom-scrollbar::-webkit-scrollbar {
  width: 4px;
}
.custom-scrollbar::-webkit-scrollbar-track {
  background: transparent;
}
.custom-scrollbar::-webkit-scrollbar-thumb {
  background: #374151;
  border-radius: 4px;
}
.custom-scrollbar:hover::-webkit-scrollbar-thumb {
  background: #4B5563;
}

/* Page transitions */
.fade-slide-enter-active,
.fade-slide-leave-active {
  transition: all 0.3s ease;
}
.fade-slide-enter-from {
  opacity: 0;
  transform: translateY(10px);
}
.fade-slide-leave-to {
  opacity: 0;
  transform: translateY(-10px);
}
</style>
