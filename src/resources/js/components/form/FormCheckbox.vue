<script setup lang="ts">
import { Check } from '@lucide/vue';
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        modelValue: boolean;
        label?: string;
        disabled?: boolean;
        id?: string;
        name?: string;
        /** Ids of the elements that describe the checkbox (help text, error) */
        describedby?: string;
        invalid?: boolean;
        /** The form cannot be sent without ticking it: the browser says so before sending */
        required?: boolean;
    }>(),
    {
        label: '',
        disabled: false,
        id: '',
        name: '',
        describedby: '',
        invalid: false,
        required: false,
    }
);

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
}>();

const checkboxId = computed(
    () => props.id || `checkbox-${Math.random().toString(36).substring(2, 9)}`
);

function toggle(): void {
    if (!props.disabled) {
        emit('update:modelValue', !props.modelValue);
    }
}
</script>

<template>
    <label
        :for="checkboxId"
        class="inline-flex items-start gap-3 cursor-pointer group"
        :class="{ 'opacity-50 cursor-not-allowed': disabled }"
    >
        <!-- Hidden input for accessibility -->
        <input
            :id="checkboxId"
            type="checkbox"
            :name="name"
            :checked="modelValue"
            :disabled="disabled"
            :required="required"
            :aria-describedby="describedby || undefined"
            :aria-invalid="invalid ? 'true' : undefined"
            class="peer sr-only"
            @change="toggle"
        />

        <!-- Custom checkbox visual -->
        <div
            class="mt-0.5 h-5 w-5 shrink-0 rounded-md border-2 flex items-center justify-center transition-all duration-150 peer-focus:ring-2 peer-focus:ring-primary-500 peer-focus:ring-offset-2 dark:peer-focus:ring-offset-neutral-900"
            :class="[
                modelValue
                    ? 'bg-primary-600 border-primary-600 dark:bg-primary-500 dark:border-primary-500'
                    : 'bg-surface border-neutral-300 dark:border-neutral-600',
                !disabled &&
                    !modelValue &&
                    'group-hover:border-primary-400 dark:group-hover:border-primary-500',
                !disabled &&
                    modelValue &&
                    'group-hover:bg-primary-700 dark:group-hover:bg-primary-400',
            ]"
        >
            <!-- Checkmark with animation -->
            <Check
                class="h-3 w-3 transition-all duration-150 text-white"
                :class="modelValue ? 'opacity-100 scale-100' : 'opacity-0 scale-0'"
                :stroke-width="3"
                aria-hidden="true"
            />
        </div>

        <!-- Label -->
        <span v-if="label || $slots.default" class="text-sm text-base-secondary select-none">
            <slot>{{ label }}</slot>
        </span>
    </label>
</template>
