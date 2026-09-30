<template>
  <div class="min-h-screen bg-gray-50 flex flex-col md:flex-row font-sans">
    <!-- Sidebar / Auth Form Placeholder Container -->
    <div class="flex-1 flex flex-col justify-center items-center p-6 md:p-12">
      <div class="w-full max-w-md bg-white rounded-2xl shadow-xl p-8 transition-all duration-300">
        <div class="mb-8 text-center">
          <div class="mx-auto w-12 h-12 bg-indigo-100 rounded-full flex items-center justify-center mb-4">
            <svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>
          </div>
          <h2 class="text-3xl font-extrabold text-gray-900 mb-2">Forgot Password</h2>
          <p class="text-gray-500">Enter your email address and we'll send you a link to reset your password.</p>
        </div>

        <div v-if="success" class="bg-green-50 border-l-4 border-green-500 p-4 rounded-md flex items-start gap-3 mb-6">
          <svg class="w-5 h-5 text-green-500 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
          <p class="text-sm text-green-700">Check your email for a link to reset your password. If it doesn't appear within a few minutes, check your spam folder.</p>
        </div>

        <form v-else @submit.prevent="handleForgot" class="space-y-6">
          <!-- Error Alert -->
          <div v-if="error" class="bg-red-50 border-l-4 border-red-500 p-4 rounded-md flex items-start gap-3">
            <svg class="w-5 h-5 text-red-500 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
            <p class="text-sm text-red-700">{{ error }}</p>
          </div>

          <div>
            <label for="email" class="block text-sm font-medium text-gray-700 mb-1">Email Address</label>
            <input 
              id="email" 
              v-model="email" 
              type="email" 
              required 
              class="w-full px-4 py-3 rounded-lg border border-gray-300 focus:ring-2 focus:ring-indigo-600 focus:border-indigo-600 transition-colors shadow-sm"
              placeholder="you@example.com"
            >
          </div>

          <button 
            type="submit" 
            :disabled="loading"
            class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-sm text-sm font-medium text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 transition-all duration-200 disabled:opacity-70 disabled:cursor-not-allowed"
          >
            <svg v-if="loading" class="animate-spin -ml-1 mr-3 h-5 w-5 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
              <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
            <span v-if="!loading">Send Reset Link</span>
            <span v-else>Sending...</span>
          </button>
        </form>

        <div class="mt-8 text-center">
          <router-link to="/login" class="text-sm font-medium text-indigo-600 hover:text-indigo-500 transition-colors flex items-center justify-center gap-1">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
            Back to login
          </router-link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import authApi from '@/api/auth';

const email = ref('');
const loading = ref(false);
const error = ref('');
const success = ref(false);

const handleForgot = async () => {
  loading.value = true;
  error.value = '';
  
  try {
    await authApi.forgotPassword({ email: email.value });
    success.value = true;
  } catch (err) {
    error.value = err.message || 'Something went wrong. Please try again.';
  } finally {
    loading.value = false;
  }
};
</script>
