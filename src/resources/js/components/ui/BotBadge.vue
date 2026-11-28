<script setup lang="ts">
/**
 * The «Bot» label (core#874), public API: modules draw it next to the name of an author that is a
 * bot (core#863), an account that is not a person. It is plain text, never a link or a card: a bot
 * has no profile. `sm` sits next to a name in a post header or a list row, `md` stands on its own.
 */
import { computed } from 'vue';
import { Bot } from '@lucide/vue';
import { useI18n } from 'vue-i18n';

const props = withDefaults(
    defineProps<{
        size?: 'sm' | 'md';
    }>(),
    { size: 'sm' }
);

const { t } = useI18n();

const small = computed(() => props.size === 'sm');
</script>

<template>
    <span
        class="inline-flex shrink-0 items-center rounded-full border border-default bg-muted font-medium text-base-secondary"
        :class="small ? 'gap-1 px-1.5 py-px text-xs' : 'gap-1.5 px-2.5 py-0.5 text-sm'"
        data-bot-badge
    >
        <Bot class="shrink-0" :class="small ? 'h-3 w-3' : 'h-4 w-4'" aria-hidden="true" />
        <span>{{ t('bots.badge') }}</span>
    </span>
</template>
