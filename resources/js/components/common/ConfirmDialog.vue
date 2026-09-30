<template>
    <transition
        enter-active-class="ease-out duration-300"
        enter-from-class="opacity-0"
        enter-to-class="opacity-100"
        leave-active-class="ease-in duration-200"
        leave-from-class="opacity-100"
        leave-to-class="opacity-0"
    >
        <div v-if="show" class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-0">
            <div class="fixed inset-0 bg-gray-900/75 backdrop-blur-sm transition-opacity" @click="$emit('cancel')"></div>
            
            <div class="relative bg-white dark:bg-gray-800 rounded-xl shadow-2xl w-full max-w-md overflow-hidden transition-all transform scale-100">
                <div class="p-6">
                    <div class="flex items-start gap-4">
                        <div class="shrink-0 flex items-center justify-center w-10 h-10 rounded-full" :class="iconBgClass">
                            <svg class="w-6 h-6" :class="iconColorClass" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path v-if="variant === 'danger'" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                <path v-else-if="variant === 'info'" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                <path v-else stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                        </div>
                        <div class="flex-1 mt-1">
                            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ title }}</h3>
                            <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ message }}</p>
                        </div>
                    </div>
                </div>
                
                <div class="bg-gray-50 dark:bg-gray-700/50 px-6 py-4 flex justify-end gap-3">
                    <button 
                        @click="$emit('cancel')"
                        class="px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500 transition-colors"
                    >
                        {{ cancelLabel }}
                    </button>
                    <button 
                        @click="$emit('confirm')"
                        class="px-4 py-2 text-sm font-medium text-white rounded-lg focus:outline-none focus:ring-2 focus:ring-offset-2 transition-colors"
                        :class="buttonClass"
                    >
                        {{ confirmLabel }}
                    </button>
                </div>
            </div>
        </div>
    </transition>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, required: true },
    message: { type: String, required: true },
    confirmLabel: { type: String, default: 'Confirm' },
    cancelLabel: { type: String, default: 'Cancel' },
    variant: { 
        type: String, 
        default: 'warning',
        validator: (val) => ['danger', 'warning', 'info'].includes(val)
    }
});

defineEmits(['confirm', 'cancel']);

const iconBgClass = computed(() => {
    switch (props.variant) {
        case 'danger': return 'bg-red-100 dark:bg-red-900/30';
        case 'info': return 'bg-blue-100 dark:bg-blue-900/30';
        case 'warning': default: return 'bg-amber-100 dark:bg-amber-900/30';
    }
});

const iconColorClass = computed(() => {
    switch (props.variant) {
        case 'danger': return 'text-red-600 dark:text-red-500';
        case 'info': return 'text-blue-600 dark:text-blue-500';
        case 'warning': default: return 'text-amber-600 dark:text-amber-500';
    }
});

const buttonClass = computed(() => {
    switch (props.variant) {
        case 'danger': return 'bg-red-600 hover:bg-red-700 focus:ring-red-500';
        case 'info': return 'bg-blue-600 hover:bg-blue-700 focus:ring-blue-500';
        case 'warning': default: return 'bg-amber-600 hover:bg-amber-700 focus:ring-amber-500';
    }
});
</script>
