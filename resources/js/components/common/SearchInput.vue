<template>
    <div class="relative">
        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
            <svg class="h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
            </svg>
        </div>
        <input 
            type="text" 
            :value="modelValue"
            @input="onInput"
            :placeholder="placeholder"
            class="block w-full rounded-md border-0 py-2 pl-10 pr-10 text-gray-900 dark:text-white dark:bg-gray-800 ring-1 ring-inset ring-gray-300 dark:ring-gray-600 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-primary-600 sm:text-sm sm:leading-6 transition-shadow"
        />
        <button 
            v-if="modelValue" 
            @click="clear"
            class="absolute inset-y-0 right-0 flex items-center pr-3 text-gray-400 hover:text-gray-600 dark:hover:text-gray-300 focus:outline-none"
        >
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
        </button>
    </div>
</template>

<script setup>
import { ref } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: '' },
    placeholder: { type: String, default: 'Search...' },
    debounce: { type: Number, default: 300 }
});

const emit = defineEmits(['update:modelValue']);

let timeout = null;

const onInput = (e) => {
    const val = e.target.value;
    if (timeout) clearTimeout(timeout);
    
    if (props.debounce === 0) {
        emit('update:modelValue', val);
    } else {
        timeout = setTimeout(() => {
            emit('update:modelValue', val);
        }, props.debounce);
    }
};

const clear = () => {
    emit('update:modelValue', '');
};
</script>
