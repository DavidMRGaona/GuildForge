<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { UserRound } from '@lucide/vue';
import { initialsOf } from '@/utils/initials';
import type { MessagingPerson } from '@/types/messaging';

/**
 * The round picture of somebody in a conversation: their avatar, else the initials of their public
 * name, else a person icon (an erased account). Decorative: the name is always written next to it.
 */
interface Props {
    person: MessagingPerson | null;
    size?: 'sm' | 'md';
}

const props = withDefaults(defineProps<Props>(), { size: 'md' });

// A photo that fails to load shows the initials, never a broken image
const failed = ref(false);
watch(
    () => props.person?.avatarUrl,
    () => {
        failed.value = false;
    }
);

const initials = computed(() =>
    props.person && !props.person.erased ? initialsOf(props.person.name) : ''
);
const sizeClass = computed(() =>
    props.size === 'sm' ? 'size-7 text-[0.625rem]' : 'size-9 text-xs'
);
</script>

<template>
    <span
        class="flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-neutral-200 font-semibold text-base-secondary dark:bg-neutral-700"
        :class="sizeClass"
        aria-hidden="true"
    >
        <img
            v-if="person?.avatarUrl && !failed"
            :src="person.avatarUrl"
            alt=""
            class="size-full object-cover"
            loading="lazy"
            @error="failed = true"
        />
        <template v-else-if="initials">{{ initials }}</template>
        <UserRound v-else class="size-1/2 text-neutral-500 dark:text-neutral-400" />
    </span>
</template>
