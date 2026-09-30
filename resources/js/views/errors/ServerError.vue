<template>
  <div class="min-h-screen bg-gray-50 flex flex-col justify-center items-center px-4 sm:px-6 lg:px-8 font-sans">
    <div class="max-w-md w-full space-y-8 text-center">
      <div>
        <h1 class="text-9xl font-extrabold text-red-500">500</h1>
        <h2 class="mt-6 text-3xl font-bold text-gray-900 tracking-tight">Internal Server Error</h2>
        <p class="mt-4 text-lg text-gray-500">Oops! Something went wrong on our end. We're working to fix it.</p>
      </div>
      <div class="mt-8 flex justify-center gap-4">
        <button @click="retry" class="inline-flex items-center justify-center px-6 py-3 border border-transparent text-base font-medium rounded-md text-white bg-indigo-600 hover:bg-indigo-700 shadow-sm transition-colors">
          <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
          Try Again
        </button>
        <router-link to="/dashboard" class="inline-flex items-center justify-center px-6 py-3 border border-gray-300 text-base font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50 shadow-sm transition-colors">
          Dashboard
        </router-link>
      </div>
    </div>
  </div>
</template>

<script setup>
const retry = () => {
  window.location.reload();
};
</script>
