<script setup lang="ts">
import type { LinkedTextLines, LinkedTextSegment } from '@/types/linkedText';

/**
 * A plain text people wrote, cut on the server into lines and pieces of text and links
 * (`LinkedPlainText`). Every piece is drawn as text, never as HTML; links carry
 * `rel="nofollow ugc noopener"`, and only http/https addresses are linked whatever the server sent.
 * Classes given to it go to its paragraph.
 */
defineProps<{
    lines: LinkedTextLines;
}>();

const WEB_ADDRESS = /^https?:\/\//i;

function linkOf(segment: LinkedTextSegment): string | null {
    return segment.href !== null && WEB_ADDRESS.test(segment.href) ? segment.href : null;
}
</script>

<template>
    <p>
        <template v-for="(line, lineIndex) in lines" :key="lineIndex">
            <br v-if="lineIndex > 0" />
            <template v-for="(segment, segmentIndex) in line" :key="segmentIndex">
                <a
                    v-if="linkOf(segment)"
                    :href="linkOf(segment) ?? undefined"
                    rel="nofollow ugc noopener"
                    class="rounded-sm text-primary underline underline-offset-2 hover:text-base-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2 focus-visible:ring-offset-surface"
                    >{{ segment.text }}</a><template v-else>{{ segment.text }}</template>
            </template>
        </template>
    </p>
</template>
