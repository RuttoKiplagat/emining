<template>
    <Badge :variant="badgeVariant" :size="size">
        {{ formattedStatus }}
    </Badge>
</template>

<script setup>
import { computed } from 'vue';
import Badge from './Badge.vue';

const props = defineProps({
    status: {
        type: String,
        required: true
    },
    size: {
        type: String,
        default: 'md'
    }
});

const badgeVariant = computed(() => {
    const s = props.status.toLowerCase();
    if (['active', 'completed', 'approved', 'paid', 'success'].includes(s)) return 'success';
    if (['pending', 'processing', 'in_progress', 'draft'].includes(s)) return 'warning';
    if (['inactive', 'cancelled', 'rejected', 'failed', 'suspended'].includes(s)) return 'danger';
    if (['info', 'new', 'published'].includes(s)) return 'info';
    return 'gray';
});

const formattedStatus = computed(() => {
    if (!props.status) return '';
    const s = props.status.replace(/_/g, ' ');
    return s.charAt(0).toUpperCase() + s.slice(1).toLowerCase();
});
</script>
