<script setup lang="ts">
import { computed, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import LinkedText from '@/components/ui/LinkedText.vue';
import type { LinkedTextLines } from '@/types/linkedText';

/**
 * «Información para los inscritos» of a record (core#1006), on the record's page: the lines of
 * `App\Domain\Text\ParticipantInformation::lines()`, drawn as text and links, never as HTML.
 * Draws nothing without lines. Who sees it (registered people and organizers only) is the module's
 * decision: send the lines only to them, and an empty list to everybody else.
 */
const props = withDefaults(
    defineProps<{
        lines: LinkedTextLines;
        /** Heading of the block; «Información para los inscritos» when not given, none when '' (as in the mail) */
        title?: string | undefined;
        /** Level of the heading in the page's outline */
        headingLevel?: 2 | 3 | 4;
    }>(),
    {
        title: undefined,
        headingLevel: 2,
    }
);

const { t } = useI18n();
const headingId = useId();
const defaultTitle = computed(() => t('participantInformation.title'));
const heading = computed(() => (props.title ?? defaultTitle.value).trim());
const headingTag = computed(() => `h${props.headingLevel}`);
</script>

<template>
    <!-- The left border's colour is important: `.border-default` comes after Tailwind's utilities and would grey it -->
    <section
        v-if="lines.length > 0"
        :aria-labelledby="heading !== '' ? headingId : undefined"
        :aria-label="heading === '' ? defaultTitle : undefined"
        class="rounded-lg border border-l-4 border-default border-l-primary-500! bg-surface p-4 sm:p-5"
    >
        <component
            :is="headingTag"
            v-if="heading !== ''"
            :id="headingId"
            class="mb-2 text-base font-semibold text-base-primary"
        >
            {{ heading }}
        </component>
        <LinkedText
            :lines="lines"
            class="break-words text-sm leading-relaxed text-base-secondary"
        />
    </section>
</template>
