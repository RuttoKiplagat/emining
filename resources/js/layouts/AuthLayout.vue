<template>
  <div class="min-h-screen flex flex-col md:flex-row bg-gray-50 font-sans">
    <!-- Left side: Branding (Hidden on mobile) -->
    <div class="hidden md:flex md:w-1/2 lg:w-3/5 bg-gradient-to-br from-indigo-900 via-blue-900 to-indigo-800 p-12 text-white flex-col justify-between relative overflow-hidden">
      <!-- Decorative background elements -->
      <div class="absolute top-0 left-0 w-full h-full overflow-hidden z-0 opacity-20">
        <div class="absolute -top-[20%] -left-[10%] w-[50%] h-[50%] rounded-full bg-blue-400 blur-3xl"></div>
        <div class="absolute bottom-[10%] right-[5%] w-[40%] h-[40%] rounded-full bg-indigo-400 blur-3xl"></div>
      </div>
      
      <div class="relative z-10 flex items-center gap-4">
        <!-- Logo Placeholder -->
        <div class="w-12 h-12 bg-white rounded-lg flex items-center justify-center text-indigo-900 font-bold text-2xl shadow-lg">
          E
        </div>
        <div>
          <h1 class="text-2xl font-bold tracking-wide">Emining Training Institute</h1>
          <p class="text-blue-200 text-sm font-medium">Academic Management System</p>
        </div>
      </div>

      <div class="relative z-10 max-w-xl">
        <h2 class="text-5xl font-extrabold mb-6 leading-tight">Empowering<br/>Educational<br/>Excellence</h2>
        <p class="text-lg text-blue-100 leading-relaxed mb-8">
          Welcome to the new standard in academic management. Streamline operations, enhance student experiences, and drive institutional growth with our comprehensive platform.
        </p>
      </div>

      <div class="relative z-10 text-sm text-blue-300">
        &copy; {{ new Date().getFullYear() }} Emining Training Institute. All rights reserved.
      </div>
    </div>

    <!-- Right side: Auth Form -->
    <div class="flex-1 flex flex-col justify-center items-center p-6 md:p-12 relative">
      <!-- Mobile Logo Header -->
      <div class="md:hidden flex flex-col items-center mb-8 gap-3">
        <div class="w-14 h-14 bg-indigo-600 rounded-lg flex items-center justify-center text-white font-bold text-3xl shadow-lg">
          E
        </div>
        <div class="text-center">
          <h1 class="text-xl font-bold text-gray-900">Emining Training Institute</h1>
          <p class="text-indigo-600 text-sm font-medium">Academic Management System</p>
        </div>
      </div>

      <div class="w-full max-w-md bg-white rounded-2xl shadow-xl p-8 relative z-10 border border-gray-100 transition-all duration-300 hover:shadow-2xl">
        <slot></slot>
      </div>
    </div>
  </div>
</template>

<script setup>
// Auth layout component
</script>

<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap');

.font-sans {
  font-family: 'Inter', sans-serif;
}
</style>
