<script setup lang="ts">
import type { MessageSegment } from '@/types/messaging';

/**
 * The text of a private message (core#902), cut on the server into lines and pieces of text and
 * links. Every piece is drawn as text, never as HTML, and only http/https addresses arrive as
 * links, which open apart and carry `rel="nofollow ugc noopener"`. Blank lines split paragraphs.
 */
type Lines = ReadonlyArray<ReadonlyArray<Readonly<MessageSegment>>>;

interface Props {
    lines: Lines;
}

const props = defineProps<Props>();

/** Lines grouped into paragraphs: an empty line ends one (the server keeps at most two breaks). */
function paragraphsOf(lines: Lines): Lines[] {
    const paragraphs: Lines[] = [];
    let current: Array<Lines[number]> = [];

    for (const line of lines) {
        const empty = line.every((segment) => segment.text === '');
        if (empty) {
            if (current.length > 0) {
                paragraphs.push(current);
                current = [];
            }
            continue;
        }
        current.push(line);
    }
    if (current.length > 0) {
        paragraphs.push(current);
    }

    return paragraphs;
}
</script>

<template>
    <div class="space-y-2 break-words text-sm leading-relaxed">
        <p
            v-for="(paragraph, paragraphIndex) in paragraphsOf(props.lines)"
            :key="paragraphIndex"
            class="whitespace-pre-wrap"
        >
            <template v-for="(line, lineIndex) in paragraph" :key="lineIndex">
                <br v-if="lineIndex > 0" />
                <template v-for="(segment, segmentIndex) in line" :key="segmentIndex">
                    <a
                        v-if="segment.href"
                        :href="segment.href"
                        target="_blank"
                        rel="nofollow ugc noopener"
                        class="rounded-sm underline underline-offset-2 hover:opacity-80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-1"
                        >{{ segment.text }}</a><template v-else>{{ segment.text }}</template>
                </template>
            </template>
        </p>
    </div>
</template>
