<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import type { MenuItem } from '@/types/navigation';
import { isInertiaPage } from '@/utils/inertiaLinks';

/**
 * A menu link in a footer, the same in the fixed one and in the `core.links` block.
 */
const props = defineProps<{
    item: MenuItem;
}>();

// Absolute addresses, the panel and files are plain links: only Inertia pages are visited client-side
const isPage = computed(() => isInertiaPage(props.item.href));
</script>

<template>
    <Link
        v-if="isPage"
        :href="item.href"
        :target="item.target"
        class="text-sm text-neutral-300 transition-colors hover:text-primary dark:text-neutral-400 dark:hover:text-primary"
    >
        {{ item.label }}
    </Link>
    <a
        v-else
        :href="item.href"
        :target="item.target"
        :rel="item.target === '_blank' ? 'noopener noreferrer' : undefined"
        class="text-sm text-neutral-300 transition-colors hover:text-primary dark:text-neutral-400 dark:hover:text-primary"
    >
        {{ item.label }}
    </a>
</template>
