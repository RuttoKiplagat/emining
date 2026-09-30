<template>
  <div class="min-h-screen bg-gray-50 flex flex-col justify-center items-center px-4 sm:px-6 lg:px-8 font-sans">
    <div class="max-w-md w-full space-y-8 text-center">
      <div>
        <div class="mx-auto w-24 h-24 bg-red-100 rounded-full flex items-center justify-center mb-6">
          <svg class="w-12 h-12 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
        </div>
        <h1 class="text-4xl font-extrabold text-gray-900 tracking-tight">Access Denied</h1>
        <h2 class="mt-2 text-xl font-medium text-gray-600">403 Forbidden</h2>
        <p class="mt-4 text-base text-gray-500">You don't have permission to access this resource. Please contact your administrator if you believe this is a mistake.</p>
      </div>
      <div class="mt-8 flex justify-center gap-4">
        <button @click="$router.back()" class="inline-flex items-center justify-center px-6 py-3 border border-gray-300 text-base font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50 shadow-sm transition-colors">
          Go Back
        </button>
        <router-link to="/dashboard" class="inline-flex items-center justify-center px-6 py-3 border border-transparent text-base font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition-colors">
          Dashboard
        </router-link>
      </div>
    </div>
  </div>
</template>

<script setup>
// 403 Error page
</script>
