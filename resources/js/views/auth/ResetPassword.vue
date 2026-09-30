<template>
  <div class="min-h-screen bg-gray-50 flex flex-col md:flex-row font-sans">
    <!-- Sidebar / Auth Form Placeholder Container -->
    <div class="flex-1 flex flex-col justify-center items-center p-6 md:p-12">
      <div class="w-full max-w-md bg-white rounded-2xl shadow-xl p-8 transition-all duration-300">
        <div class="mb-8 text-center">
          <div class="mx-auto w-12 h-12 bg-indigo-100 rounded-full flex items-center justify-center mb-4">
            <svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
          </div>
          <h2 class="text-3xl font-extrabold text-gray-900 mb-2">Reset Password</h2>
          <p class="text-gray-500">Create a new, strong password for your account.</p>
        </div>

        <div v-if="success" class="bg-green-50 border-l-4 border-green-500 p-4 rounded-md flex items-start gap-3 mb-6">
          <svg class="w-5 h-5 text-green-500 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
          <div class="flex-1">
            <h3 class="text-sm font-medium text-green-800">Password Reset Successfully</h3>
            <p class="text-sm text-green-700 mt-1">Your password has been changed successfully. You can now log in with your new password.</p>
            <div class="mt-4">
              <router-link to="/login" class="inline-flex items-center px-4 py-2 border border-transparent text-sm font-medium rounded-md text-green-700 bg-green-100 hover:bg-green-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500">
                Go to Login
              </router-link>
            </div>
          </div>
        </div>

        <form v-else @submit.prevent="handleReset" class="space-y-6">
          <!-- Error Alert -->
          <div v-if="error" class="bg-red-50 border-l-4 border-red-500 p-4 rounded-md flex items-start gap-3">
            <svg class="w-5 h-5 text-red-500 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
            <p class="text-sm text-red-700">{{ error }}</p>
          </div>

          <!-- Hidden email input for accessibility/managers -->
          <div>
            <label for="email" class="block text-sm font-medium text-gray-700 mb-1">Email Address</label>
            <input 
              id="email" 
              v-model="form.email" 
              type="email" 
              required 
              readonly
              class="w-full px-4 py-3 rounded-lg border border-gray-300 bg-gray-50 focus:ring-2 focus:ring-indigo-600 focus:border-indigo-600 transition-colors shadow-sm text-gray-500 cursor-not-allowed"
            >
          </div>

          <div>
            <label for="password" class="block text-sm font-medium text-gray-700 mb-1">New Password</label>
            <input 
              id="password" 
              v-model="form.password" 
              type="password" 
              required 
              class="w-full px-4 py-3 rounded-lg border border-gray-300 focus:ring-2 focus:ring-indigo-600 focus:border-indigo-600 transition-colors shadow-sm"
              placeholder="••••••••"
            >
          </div>

          <div>
            <label for="password_confirmation" class="block text-sm font-medium text-gray-700 mb-1">Confirm New Password</label>
            <input 
              id="password_confirmation" 
              v-model="form.password_confirmation" 
              type="password" 
              required 
              class="w-full px-4 py-3 rounded-lg border border-gray-300 focus:ring-2 focus:ring-indigo-600 focus:border-indigo-600 transition-colors shadow-sm"
              placeholder="••••••••"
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
            <span v-if="!loading">Reset Password</span>
            <span v-else>Resetting...</span>
          </button>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { useRoute } from 'vue-router';

const route = useRoute();

const form = reactive({
  email: '',
  password: '',
  password_confirmation: '',
  token: ''
});

const loading = ref(false);
const error = ref('');
const success = ref(false);

onMounted(() => {
  // Pre-fill email and token from URL query params
  if (route.query.email) {
    form.email = route.query.email;
  }
  if (route.query.token) {
    form.token = route.query.token;
  }
});

const handleReset = async () => {
  if (form.password !== form.password_confirmation) {
    error.value = 'Passwords do not match.';
    return;
  }

  loading.value = true;
  error.value = '';
  
  try {
    // Simulate API call
    await new Promise(resolve => setTimeout(resolve, 1000));
    success.value = true;
  } catch (err) {
    error.value = err.response?.data?.message || 'Something went wrong. Please try again or request a new reset link.';
  } finally {
    loading.value = false;
  }
};
</script>
