<template>
  <div class="py-6 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto space-y-6 font-sans">
    
    <!-- Welcome Header -->
    <div class="bg-gradient-to-r from-indigo-800 to-blue-700 rounded-2xl p-6 sm:p-8 text-white shadow-lg relative overflow-hidden">
      <!-- Decorative circles -->
      <div class="absolute top-0 right-0 -mt-4 -mr-4 w-32 h-32 bg-white opacity-10 rounded-full blur-xl"></div>
      <div class="absolute bottom-0 right-20 w-24 h-24 bg-white opacity-10 rounded-full blur-lg"></div>
      
      <div class="relative z-10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 class="text-3xl font-bold mb-2 text-white">Welcome back, {{ auth.userName }}!</h1>
          <p class="text-indigo-100 text-lg">Here's what's happening at Emining Training Institute today.</p>
        </div>
        <div>
          <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium bg-white text-indigo-800 shadow-sm">
            {{ userRoleLabel }}
          </span>
        </div>
      </div>
    </div>

    <!-- Quick Stats Grid -->
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
      
      <!-- Stat Card 1 -->
      <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-col transition-all duration-300 hover:shadow-md hover:border-indigo-100 group">
        <div class="flex items-center justify-between mb-4">
          <h3 class="text-sm font-medium text-gray-500 uppercase tracking-wider">Total Students</h3>
          <div class="p-2 bg-indigo-50 rounded-lg group-hover:bg-indigo-100 transition-colors">
            <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
          </div>
        </div>
        <div class="text-3xl font-bold text-gray-900">1,248</div>
        <div class="mt-2 text-sm">
          <span class="text-green-500 font-medium flex items-center gap-1">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 10l7-7m0 0l7 7m-7-7v18"></path></svg>
            12%
          </span>
          <span class="text-gray-500 ml-1">since last month</span>
        </div>
      </div>

      <!-- Stat Card 2 -->
      <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-col transition-all duration-300 hover:shadow-md hover:border-blue-100 group">
        <div class="flex items-center justify-between mb-4">
          <h3 class="text-sm font-medium text-gray-500 uppercase tracking-wider">Total Staff</h3>
          <div class="p-2 bg-blue-50 rounded-lg group-hover:bg-blue-100 transition-colors">
            <svg class="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
          </div>
        </div>
        <div class="text-3xl font-bold text-gray-900">156</div>
        <div class="mt-2 text-sm">
          <span class="text-green-500 font-medium flex items-center gap-1">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 10l7-7m0 0l7 7m-7-7v18"></path></svg>
            2
          </span>
          <span class="text-gray-500 ml-1">new this week</span>
        </div>
      </div>

      <!-- Stat Card 3 -->
      <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-col transition-all duration-300 hover:shadow-md hover:border-purple-100 group">
        <div class="flex items-center justify-between mb-4">
          <h3 class="text-sm font-medium text-gray-500 uppercase tracking-wider">Programs</h3>
          <div class="p-2 bg-purple-50 rounded-lg group-hover:bg-purple-100 transition-colors">
            <svg class="w-5 h-5 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
          </div>
        </div>
        <div class="text-3xl font-bold text-gray-900">42</div>
        <div class="mt-2 text-sm">
          <span class="text-gray-500">Across 8 departments</span>
        </div>
      </div>

      <!-- Stat Card 4 -->
      <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-col transition-all duration-300 hover:shadow-md hover:border-emerald-100 group">
        <div class="flex items-center justify-between mb-4">
          <h3 class="text-sm font-medium text-gray-500 uppercase tracking-wider">Fee Collection</h3>
          <div class="p-2 bg-emerald-50 rounded-lg group-hover:bg-emerald-100 transition-colors">
            <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
          </div>
        </div>
        <div class="text-3xl font-bold text-gray-900">85%</div>
        <div class="mt-2 text-sm">
          <span class="text-gray-500">Of expected revenue</span>
        </div>
      </div>

    </div>

    <!-- Recent Activity Placeholder -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mt-6">
      <h3 class="text-lg font-medium text-gray-900 mb-4">Recent Activity</h3>
      <div class="text-center py-10 text-gray-500">
        <svg class="mx-auto h-12 w-12 text-gray-400 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
        <p>No recent activity to display.</p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useAuthStore } from '@/stores/auth';
import { ROLES } from '@/utils/permissions';

const auth = useAuthStore();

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
</script>
