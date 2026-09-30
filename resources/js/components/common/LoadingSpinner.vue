<template>
    <div :class="['inline-block animate-spin rounded-full border-solid border-current border-r-transparent align-[-0.125em] motion-reduce:animate-[spin_1.5s_linear_infinite]', sizeClass, colorClass]" role="status">
        <span class="!absolute !-m-px !h-px !w-px !overflow-hidden !whitespace-nowrap !border-0 !p-0 ![clip:rect(0,0,0,0)]">Loading...</span>
    </div>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    size: {
        type: String,
        default: 'md',
        validator: (val) => ['sm', 'md', 'lg'].includes(val)
    },
    color: {
        type: String,
        default: 'text-primary-600'
    }
});

const sizeClass = computed(() => {
    switch (props.size) {
        case 'sm': return 'h-4 w-4 border-2';
        case 'lg': return 'h-10 w-10 border-4';
        case 'md':
        default: return 'h-6 w-6 border-2';
    }
});

const colorClass = computed(() => {
    if (props.color.startsWith('text-')) return props.color;
    return `text-${props.color}-600`;
});
</script>
