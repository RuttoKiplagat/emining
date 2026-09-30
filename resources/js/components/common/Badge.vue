<template>
    <span 
        class="inline-flex items-center font-medium rounded-full"
        :class="[variantClasses, sizeClasses]"
    >
        <slot></slot>
    </span>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    variant: {
        type: String,
        default: 'gray',
        validator: (val) => ['primary', 'success', 'warning', 'danger', 'info', 'gray'].includes(val)
    },
    size: {
        type: String,
        default: 'md',
        validator: (val) => ['sm', 'md'].includes(val)
    }
});

const variantClasses = computed(() => {
    const variants = {
        primary: 'bg-primary-100 text-primary-800 dark:bg-primary-900/30 dark:text-primary-400',
        success: 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400',
        warning: 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400',
        danger: 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-400',
        info: 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400',
        gray: 'bg-gray-100 text-gray-800 dark:bg-gray-800 dark:text-gray-300'
    };
    return variants[props.variant];
});

const sizeClasses = computed(() => {
    const sizes = {
        sm: 'px-2 py-0.5 text-xs',
        md: 'px-2.5 py-0.5 text-sm'
    };
    return sizes[props.size];
});
</script>
