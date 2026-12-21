<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { CalendarChildLine } from '@/utils/calendarEntries';
import { resolveCalendarMetaIcon } from '@/utils/icons';

/**
 * The family of a calendar block, under its time and title (core#1044): the
 * entry it hangs from when that one is not drawn with it, and the lines for
 * the children drawn inside it. Draws nothing when there is neither.
 *
 * Inside the block, which is itself a link: plain text only, never another link.
 * A count also carries a short form (`shortText`) that app.css shows instead
 * while the calendar is narrow, where «20 partidas» would break letter by letter.
 * The block's aria-label already says all of it (EventCalendar's eventDidMount).
 */
interface Props {
    parentTitle?: string | null;
    lines?: CalendarChildLine[];
}

withDefaults(defineProps<Props>(), {
    parentTitle: null,
    lines: () => [],
});

const { t } = useI18n();
</script>

<template>
    <div v-if="parentTitle" class="calendar-event-parent">
        {{ t('calendar.children.inParent', { title: parentTitle }) }}
    </div>
    <ul v-if="lines.length > 0" class="calendar-event-children">
        <li
            v-for="line in lines"
            :key="line.key"
            :class="['calendar-event-child', { 'calendar-event-child--short': line.shortText }]"
        >
            <component
                :is="resolveCalendarMetaIcon(line.icon)"
                v-if="line.icon"
                class="calendar-event-child-icon"
                :stroke-width="2"
                aria-hidden="true"
            />
            <span class="calendar-event-child-text">{{ line.text }}</span>
            <!-- Narrow calendars show this one instead (app.css); the block's label says it all -->
            <span v-if="line.shortText" class="calendar-event-child-short" aria-hidden="true">
                {{ line.shortText }}
            </span>
        </li>
    </ul>
</template>
