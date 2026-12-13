<script setup lang="ts" generic="Key extends string">
import { nextTick, onMounted, onUnmounted, ref, useId, useTemplateRef } from 'vue';
import type { Component } from 'vue';
import { Ellipsis } from '@lucide/vue';
import { useOnNavigate } from '@/composables/useOnNavigate';

/**
 * A «⋯» of private messages (a message, a conversation): a disclosure whose short list of buttons
 * Tab moves through; the arrows go from one to the next and Escape closes it and gives the focus
 * back to the «⋯».
 */
// Inline types: the thread is public API (core#905), and a generic component's declaration cannot
// name a private interface
const props = withDefaults(
    defineProps<{
        label: string;
        items: { key: Key; label: string; icon?: Component; danger?: boolean }[];
        busy?: boolean;
        testId?: string;
    }>(),
    { busy: false, testId: 'actions-menu' }
);

const emit = defineEmits<{
    select: [key: Key];
}>();

const isOpen = ref(false);
const root = useTemplateRef<HTMLElement>('root');
const trigger = useTemplateRef<HTMLButtonElement>('trigger');
const list = useTemplateRef<HTMLElement>('list');
const panelId = useId();

function close(returnFocus: boolean): void {
    isOpen.value = false;
    if (returnFocus) {
        void nextTick(() => trigger.value?.focus());
    }
}

async function toggle(): Promise<void> {
    if (props.busy) {
        return;
    }
    isOpen.value = !isOpen.value;
    if (isOpen.value) {
        await nextTick();
        list.value?.querySelector<HTMLElement>('button')?.focus();
    }
}

function choose(key: Key): void {
    close(true);
    emit('select', key);
}

function onKeydown(event: KeyboardEvent): void {
    if (!isOpen.value) {
        return;
    }
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        close(true);

        return;
    }
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
        return;
    }
    const buttons = Array.from(list.value?.querySelectorAll<HTMLElement>('button') ?? []);
    if (buttons.length === 0) {
        return;
    }
    event.preventDefault();
    const active = document.activeElement;
    const current = buttons.findIndex((button) => button === active);
    const step = event.key === 'ArrowDown' ? 1 : -1;
    const next = current === -1 ? 0 : (current + step + buttons.length) % buttons.length;
    buttons[next]?.focus();
}

function onClickOutside(event: MouseEvent): void {
    const target = event.target;
    if (isOpen.value && target instanceof Node && root.value && !root.value.contains(target)) {
        close(false);
    }
}

function onFocusOut(event: FocusEvent): void {
    const next = event.relatedTarget;
    if (isOpen.value && next instanceof Node && root.value && !root.value.contains(next)) {
        close(false);
    }
}

useOnNavigate(() => close(false));

onMounted(() => document.addEventListener('click', onClickOutside));
onUnmounted(() => document.removeEventListener('click', onClickOutside));
</script>

<template>
    <div ref="root" class="relative" @keydown="onKeydown" @focusout="onFocusOut">
        <button
            ref="trigger"
            type="button"
            :aria-label="label"
            :title="label"
            :aria-expanded="isOpen"
            :aria-controls="panelId"
            :aria-disabled="busy ? 'true' : undefined"
            class="inline-flex items-center justify-center rounded-md p-1.5 text-base-secondary hover:bg-muted hover:text-base-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 aria-disabled:opacity-50"
            :data-testid="testId"
            @click.stop.prevent="toggle"
        >
            <Ellipsis class="h-4 w-4" aria-hidden="true" />
        </button>
        <div
            v-if="isOpen"
            :id="panelId"
            ref="list"
            class="absolute right-0 z-20 mt-1 w-56 overflow-hidden rounded-md border border-default bg-surface py-1 shadow-lg"
        >
            <button
                v-for="item in items"
                :key="item.key"
                type="button"
                class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-muted focus:outline-none focus-visible:bg-muted"
                :class="item.danger ? 'text-red-700 dark:text-red-400' : 'text-base-primary'"
                :data-testid="`${testId}-${item.key}`"
                @click.stop.prevent="choose(item.key)"
            >
                <component
                    :is="item.icon"
                    v-if="item.icon"
                    class="h-4 w-4 shrink-0"
                    :class="item.danger ? '' : 'text-base-secondary'"
                    aria-hidden="true"
                />
                {{ item.label }}
            </button>
        </div>
    </div>
</template>
