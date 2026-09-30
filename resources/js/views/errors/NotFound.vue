<template>
  <div class="min-h-screen bg-gray-50 flex flex-col justify-center items-center px-4 sm:px-6 lg:px-8 font-sans">
    <div class="max-w-md w-full space-y-8 text-center">
      <div>
        <h1 class="text-9xl font-extrabold text-indigo-600">404</h1>
        <h2 class="mt-6 text-3xl font-bold text-gray-900 tracking-tight">Page Not Found</h2>
        <p class="mt-4 text-lg text-gray-500">Sorry, we couldn't find the page you're looking for.</p>
      </div>
      <div class="mt-8">
        <router-link to="/dashboard" class="inline-flex items-center justify-center px-6 py-3 border border-transparent text-base font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition-colors">
          Back to Dashboard
        </router-link>
      </div>
    </div>
  </div>
</template>

<script setup>
// 404 Error page
</script>
