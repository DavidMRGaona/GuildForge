<script setup lang="ts">
import LinkedText from '@/components/ui/LinkedText.vue';
import type { ProfileTextSegment } from '@/types/profileSections';

/**
 * «Sobre mí» (`core.about`): the owner's text, cut on the server into lines and pieces of text and
 * links. Every piece is drawn as text, never as HTML, and only http/https addresses arrive as links.
 */
defineProps<{
    lines: ProfileTextSegment[][];
}>();
</script>

<template>
    <LinkedText :lines="lines" class="break-words text-sm leading-relaxed text-base-secondary" />
</template>
