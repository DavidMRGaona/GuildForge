<script setup lang="ts">
import { computed } from 'vue';
import {
    buttonClasses as classesOf,
    type ButtonSize,
    type ButtonVariant,
} from '@/utils/buttonClasses';
import LoadingSpinner from './LoadingSpinner.vue';

interface Props {
    variant?: ButtonVariant;
    size?: ButtonSize;
    disabled?: boolean;
    loading?: boolean;
    type?: 'button' | 'submit' | 'reset';
}

const props = withDefaults(defineProps<Props>(), {
    variant: 'primary',
    size: 'md',
    disabled: false,
    loading: false,
    type: 'button',
});

const emit = defineEmits<{
    click: [event: Event];
}>();

const spinnerSizes: Record<NonNullable<typeof props.size>, 'sm' | 'md' | 'lg'> = {
    sm: 'sm',
    md: 'sm',
    lg: 'md',
};

const spinnerColors: Record<NonNullable<typeof props.variant>, string> = {
    primary: 'text-white',
    secondary: 'text-base-secondary',
    danger: 'text-white',
    ghost: 'text-base-secondary',
    outline: 'text-base-secondary',
};

const buttonClasses = computed(() => classesOf({ variant: props.variant, size: props.size }));

const spinnerColor = computed(() => spinnerColors[props.variant]);

function handleClick(event: Event): void {
    if (!props.disabled && !props.loading) {
        emit('click', event);
    }
}
</script>

<template>
    <button
        :type="type"
        :disabled="disabled || loading"
        :class="buttonClasses"
        @click="handleClick"
    >
        <LoadingSpinner v-if="loading" :size="spinnerSizes[size]" :color="spinnerColor" />
        <slot />
    </button>
</template>
