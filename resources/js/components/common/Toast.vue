<template>
    <div class="fixed top-4 right-4 z-50 flex flex-col gap-2 w-full max-w-sm pointer-events-none">
        <transition-group 
            enter-active-class="transition duration-300 ease-out"
            enter-from-class="transform translate-x-full opacity-0"
            enter-to-class="transform translate-x-0 opacity-100"
            leave-active-class="transition duration-200 ease-in"
            leave-from-class="transform translate-x-0 opacity-100"
            leave-to-class="transform translate-x-full opacity-0"
        >
            <div 
                v-for="toast in uiStore.toasts" 
                :key="toast.id"
                class="pointer-events-auto rounded-lg shadow-lg backdrop-blur-md p-4 flex items-start gap-3 relative overflow-hidden"
                :class="typeClasses[toast.type]"
            >
                <div class="shrink-0 mt-0.5">
                    <svg v-if="toast.type === 'success'" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                    <svg v-else-if="toast.type === 'error'" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                    <svg v-else-if="toast.type === 'warning'" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    <svg v-else class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                </div>
                
                <div class="flex-1 text-sm font-medium">
                    {{ toast.message }}
                </div>
                
                <button 
                    @click="uiStore.removeToast(toast.id)" 
                    class="shrink-0 rounded-md p-1 hover:bg-black/10 transition-colors focus:outline-none"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </transition-group>
    </div>
</template>

<script setup>
import { useUiStore } from '../../stores/ui';

const uiStore = useUiStore();

const typeClasses = {
    success: 'bg-green-500/90 text-white border border-green-600',
    error: 'bg-red-500/90 text-white border border-red-600',
    warning: 'bg-amber-500/90 text-white border border-amber-600',
    info: 'bg-blue-500/90 text-white border border-blue-600'
};
</script>
