<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import FullCalendar from '@fullcalendar/vue3';
import dayGridPlugin from '@fullcalendar/vue3/daygrid';
import interactionPlugin from '@fullcalendar/vue3/interaction';
import listPlugin from '@fullcalendar/vue3/list';
import { useCalendarLocale } from '@/composables/useCalendarLocale';
import { VENUE_TIMEZONE } from '@/utils/datetime';
import {
    calendarClassOptions,
    calendarThemePlugin,
    calendarToolbarOptions,
    eventTimeRange,
} from '@/utils/calendarTheme';
import { availableCalendarViews, fullCalendarView, type CalendarView } from '@/utils/calendarViews';
import type {
    CalendarOptions,
    EventClickInfo,
    EventDisplayInfo,
    EventInput,
    EventSourceFuncInfo,
    EventHoveringInfo,
    MountInfo,
} from '@fullcalendar/vue3';
import type { CalendarEntry } from '@/types/models';
import {
    CALENDAR_EVENT_ORDER,
    childLines,
    collapseEntriesByActivityType,
    entryDayKey,
    entryUid,
    expandEntriesPerDay,
    nestedChildrenByParent,
    toCompactDayEvents,
    toFullCalendarEvents,
    type CalendarChildLine,
} from '@/utils/calendarEntries';
import EventFamilyLines from './EventFamilyLines.vue';
import EventTooltip from './EventTooltip.vue';

interface Props {
    compact?: boolean;
    showTooltips?: boolean;
    navigateOnClick?: boolean;
    /** Only the entries the signed-in person takes part in (personal calendar). */
    onlyMine?: boolean;
    /** View shown first; only read when the calendar mounts. */
    initialView?: CalendarView;
    /** Views offered as toolbar buttons when there are two or more (the initial one is always in). */
    views?: CalendarView[];
    /** Height in pixels, or 'auto' to grow with the content. */
    height?: number | 'auto';
}

const props = withDefaults(defineProps<Props>(), {
    compact: false,
    showTooltips: false,
    navigateOnClick: true,
    onlyMine: false,
    initialView: 'month',
    views: () => [],
    height: 'auto',
});

const viewButtons = computed<string>(() => {
    const views = availableCalendarViews(props.initialView, props.views);

    return views.length > 1 ? views.map(fullCalendarView).join(',') : '';
});

const emit = defineEmits<{
    eventSelect: [event: CalendarEntry];
    calendarClick: [];
    eventsLoaded: [events: CalendarEntry[]];
}>();

const { t, locale } = useI18n();
const calendarLocale = useCalendarLocale();
const isLoading = ref(false);
const error = ref<string | null>(null);
const eventsCache = ref<Map<string, CalendarEntry>>(new Map());
const calendarRef = ref<InstanceType<typeof FullCalendar> | null>(null);
// Children drawn inside their parent (core#1044), by the parent's uid, and how the
// entries are laid out now: the month grid draws them inside, the list as rows.
const childrenByParent = ref<Map<string, CalendarEntry[]>>(new Map());
const nestedChildUids = ref<Set<string>>(new Set());
const layout = ref<'grid' | 'list'>('grid');
// Whether the entries on screen were asked for with «only mine». The prop changes at
// once, the entries only when the new answer arrives: the children's lines follow the
// entries, or the public ones would be named one by one for a moment.
const loadedOnlyMine = ref(false);

// Tooltip state
const tooltipEvent = ref<CalendarEntry | null>(null);
const tooltipX = ref(0);
const tooltipY = ref(0);
const tooltipVisible = ref(false);

/** FullCalendar's current view, or the initial one before the calendar is mounted. */
const currentViewType = (): string => {
    const calendar = calendarRef.value;

    return calendar !== null && typeof calendar.getApi === 'function'
        ? calendar.getApi().view.type
        : fullCalendarView(props.initialView);
};

const fetchEvents = async (
    info: EventSourceFuncInfo,
    successCallback: (events: EventInput[]) => void,
    failureCallback: (error: Error) => void
): Promise<void> => {
    isLoading.value = true;
    error.value = null;

    try {
        const params = new URLSearchParams({
            start: info.startStr,
            end: info.endStr,
        });
        const askedOnlyMine = props.onlyMine;
        if (askedOnlyMine) {
            params.set('mine', '1');
        }

        const response = await fetch(`/eventos/calendario?${params}`);
        if (!response.ok) {
            throw new Error('Failed to fetch events');
        }

        const data: CalendarEntry[] = await response.json();

        // The view switches before its entries are asked for (lazyFetching is off), so this
        // is the view they are for; before the calendar is mounted it is the initial one.
        layout.value = currentViewType().startsWith('list') ? 'list' : 'grid';

        const nested = props.compact
            ? new Map<string, CalendarEntry[]>()
            : nestedChildrenByParent(data);
        childrenByParent.value = nested;
        loadedOnlyMine.value = askedOnlyMine;
        nestedChildUids.value = new Set([...nested.values()].flat().map(entryUid));

        // First venue day on screen, so long entries that started earlier still get dots
        const firstDayKey = entryDayKey(info.startStr);

        // Cache entries (keyed by a source-prefixed uid) for tooltip/detail panel access.
        // In compact mode, multi-day entries are expanded into one synthetic, single-day
        // id per covered day (see expandEntriesPerDay) so every day gets a dot; those
        // synthetic ids must still resolve back to the ORIGINAL entry (real start/end),
        // not the single-day placeholder, so the tooltip/click/aria-label always reflect
        // the entry's real duration.
        eventsCache.value.clear();
        if (props.compact) {
            data.forEach((entry) => {
                expandEntriesPerDay([entry], firstDayKey).forEach((piece) => {
                    eventsCache.value.set(entryUid(piece), entry);
                });
            });
        } else {
            data.forEach((entry) => {
                eventsCache.value.set(entryUid(entry), entry);
            });
        }

        // Emit the full, unexpanded/uncollapsed set for parent component to handle
        emit('eventsLoaded', data);

        // Compact (widget) view: expand multi-day entries into one marker per covered
        // day, then collapse same-day, multi-type entries down to one dot per type
        const displayedEntries = props.compact
            ? collapseEntriesByActivityType(expandEntriesPerDay(data, firstDayKey))
            : data;

        successCallback(
            props.compact
                ? toCompactDayEvents(displayedEntries)
                : toFullCalendarEvents(displayedEntries, layout.value)
        );
    } catch (e) {
        error.value = t('calendar.error');
        console.error('Error fetching calendar events:', e);
        failureCallback(e instanceof Error ? e : new Error('Unknown error'));
    } finally {
        isLoading.value = false;
    }
};

/**
 * Uids of the entries a rendered event stands for: the entries of the whole day
 * for a compact day event (see toCompactDayEvents), or the event itself.
 */
const eventEntryUids = (event: {
    id: string;
    extendedProps: Record<string, unknown>;
}): string[] => {
    const uids = event.extendedProps.entryUids;

    return Array.isArray(uids)
        ? uids.filter((uid): uid is string => typeof uid === 'string')
        : [event.id];
};

const baseEntryLabel = (entry: CalendarEntry): string =>
    entry.sourceType === 'event'
        ? entry.title
        : t('calendar.entryAriaLabel', { source: entry.sourceLabel, title: entry.title });

const entryTimeRange = (entry: CalendarEntry): string =>
    eventTimeRange(
        {
            allDay: false,
            start: new Date(entry.start),
            end: entry.end !== null ? new Date(entry.end) : null,
        },
        locale.value
    );

/**
 * Lines under a parent's title for its children, only where they are drawn
 * inside it: the month grid of the full calendar.
 */
const childLinesOf = (
    entry: CalendarEntry,
    drawnLayout: 'grid' | 'list' = layout.value
): CalendarChildLine[] =>
    drawnLayout === 'grid' && !props.compact
        ? childLines(
              entry,
              childrenByParent.value.get(entryUid(entry)) ?? [],
              loadedOnlyMine.value,
              entryTimeRange,
              (count) => t('calendar.children.more', { count })
          )
        : [];

/**
 * Title of the entry this one hangs from when the parent is not drawn with it
 * (it falls outside the calendar's answer, as with «only mine»), so the entry
 * still says where it happens.
 */
const outsideParentTitle = (entry: CalendarEntry): string | null =>
    entry.parent && !nestedChildUids.value.has(entryUid(entry)) ? entry.parent.title : null;

const entryLabel = (entry: CalendarEntry, viewType: string): string => {
    const lines = childLinesOf(entry, viewType.startsWith('list') ? 'list' : 'grid');
    const parentTitle = props.compact ? null : outsideParentTitle(entry);
    const extras: string[] = [];

    if (lines.length > 0) {
        extras.push(
            t('calendar.children.withChildren', {
                children: lines.map((line) => line.text).join(', '),
            })
        );
    }

    if (parentTitle !== null) {
        extras.push(t('calendar.children.inParent', { title: parentTitle }));
    }

    return [baseEntryLabel(entry), ...extras].join(', ');
};

/** What a full-size calendar block says about its family, besides its own time and title. */
const familyOf = (
    event: { id: string },
    viewType: string
): { parentTitle: string | null; lines: CalendarChildLine[] } => {
    const entry = eventsCache.value.get(event.id);
    // The view being drawn, not the one the entries were asked for: they differ
    // for a moment after switching, until the new view's entries arrive
    const drawnLayout = viewType.startsWith('list') ? 'list' : 'grid';

    return entry
        ? { parentTitle: outsideParentTitle(entry), lines: childLinesOf(entry, drawnLayout) }
        : { parentTitle: null, lines: [] };
};

const tooltipChildLines = computed<CalendarChildLine[]>(() =>
    tooltipEvent.value !== null ? childLinesOf(tooltipEvent.value) : []
);

const handleEventClick = (info: EventClickInfo): void => {
    info.jsEvent.preventDefault();

    const [firstUid] = eventEntryUids(info.event);
    const cachedEvent = firstUid !== undefined ? eventsCache.value.get(firstUid) : undefined;
    if (cachedEvent) {
        emit('eventSelect', cachedEvent);
    }

    if (props.navigateOnClick && info.event.url) {
        router.visit(info.event.url);
    }
};

const handleDateClick = (): void => {
    if (props.compact) {
        emit('calendarClick');
    }
};

const showTooltip = (uid: string, jsEvent: MouseEvent): void => {
    if (!props.showTooltips) return;

    const event = eventsCache.value.get(uid);
    if (event) {
        tooltipEvent.value = event;
        tooltipX.value = jsEvent.clientX;
        tooltipY.value = jsEvent.clientY;
        tooltipVisible.value = true;
    }
};

// A compact day event holds several dots, each with its own tooltip (see the template)
const handleMouseEnter = (info: EventHoveringInfo): void => {
    showTooltip(info.event.id, info.jsEvent);
};

const handleMouseLeave = (): void => {
    tooltipVisible.value = false;
};

/**
 * Give every rendered event a real accessible name.
 *
 * Compact (widget) mode draws one event per day holding only dots, with no
 * visible title or time, so it is named after all the day's entries.
 * Non-event activity types (e.g. game tables) are only distinguished from
 * core events by color, so keyboard/screen-reader users need a text
 * alternative independent of both the missing title and the hover-only
 * tooltip. The label replaces the visible text, so it carries the time too.
 */
const handleEventDidMount = (info: MountInfo<EventDisplayInfo>): void => {
    const labels = eventEntryUids(info.event)
        .map((uid) => eventsCache.value.get(uid))
        .filter((entry): entry is CalendarEntry => entry !== undefined)
        .map((entry) => entryLabel(entry, info.view.type));

    if (labels.length === 0) {
        return;
    }

    const time = eventTimeRange(info.event, locale.value);
    const label = labels.join('. ');

    info.el.setAttribute('aria-label', time !== '' ? `${time}, ${label}` : label);
};

const calendarOptions = computed<CalendarOptions>(() => {
    const baseOptions: CalendarOptions = {
        ...calendarClassOptions,
        plugins: [calendarThemePlugin, dayGridPlugin, listPlugin, interactionPlugin],
        initialView: fullCalendarView(props.initialView),
        // Without a named timezone FullCalendar would place entries on the
        // visitor's local day instead of the venue's.
        timeZone: VENUE_TIMEZONE,
        locale: calendarLocale.value,
        events: fetchEvents,
        eventClick: handleEventClick,
        eventDidMount: handleEventDidMount,
        dateClick: handleDateClick,
        ...(props.compact
            ? {
                  headerToolbar: {
                      left: 'prev',
                      center: 'title',
                      right: 'next',
                  },
              }
            : calendarToolbarOptions(viewButtons.value)),
        buttons: {
            today: { text: t('calendar.today') },
            dayGridMonth: { text: t('calendar.views.month') },
            listMonth: { text: t('calendar.views.list') },
        },
        noEventsText: t('calendar.noEvents'),
        height: props.height,
        fixedWeekCount: !props.compact,
        eventDisplay: props.compact ? 'list-item' : 'block',
        // A family sorts at its parent's start, the parent first (core#1044)
        eventOrder: CALENDAR_EVENT_ORDER,
        // Switching between the month and the list asks for the entries again: the
        // month draws children inside their parent, the list as rows of their own
        lazyFetching: false,
        // Month view shows the time range ("18:00–21:00") on its own line
        displayEventEnd: true,
        eventTimeFormat: {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
        },
        loading: (isLoadingArg: boolean) => {
            isLoading.value = isLoadingArg;
        },
    };

    if (props.showTooltips && !props.compact) {
        baseOptions.eventMouseEnter = handleMouseEnter;
        baseOptions.eventMouseLeave = handleMouseLeave;
    }

    return baseOptions;
});

// The event source is the same function either way: ask FullCalendar to call it again
watch(
    () => props.onlyMine,
    () => {
        calendarRef.value?.getApi().refetchEvents();
    }
);

// Update tooltip position on mouse move when visible
const handleGlobalMouseMove = (event: MouseEvent): void => {
    if (tooltipVisible.value) {
        tooltipX.value = event.clientX;
        tooltipY.value = event.clientY;
    }
};

watch(tooltipVisible, (visible) => {
    if (visible) {
        document.addEventListener('mousemove', handleGlobalMouseMove);
    } else {
        document.removeEventListener('mousemove', handleGlobalMouseMove);
    }
});
</script>

<template>
    <div :class="['event-calendar', { 'event-calendar--compact': compact }]">
        <div v-if="error" role="alert" class="mb-4 rounded-lg bg-error-light p-4 text-center">
            <p class="text-sm font-medium text-error">
                {{ error }}
            </p>
        </div>

        <div class="relative">
            <div
                v-if="isLoading"
                class="absolute inset-0 z-10 flex items-center justify-center bg-surface/70"
            >
                <div class="text-center">
                    <div
                        class="inline-block h-8 w-8 animate-spin rounded-full border-4 border-primary-500 border-t-transparent"
                    ></div>
                    <p class="mt-2 text-sm text-base-secondary">
                        {{ t('calendar.loading') }}
                    </p>
                </div>
            </div>

            <FullCalendar ref="calendarRef" :options="calendarOptions">
                <template #eventContent="arg">
                    <template v-if="compact">
                        <span
                            v-for="uid in eventEntryUids(arg.event)"
                            :key="uid"
                            class="calendar-dot"
                            :style="{
                                '--calendar-dot-color': `var(--calendar-entry-${eventsCache.get(uid)?.color ?? 'primary'})`,
                            }"
                            aria-hidden="true"
                            @mouseenter="showTooltip(uid, $event)"
                            @mouseleave="handleMouseLeave"
                        ></span>
                    </template>
                    <template v-else>
                        <!-- FullCalendar's own content (time, title), then the family (core#1044) -->
                        <div v-if="arg.timeText" :class="arg.timeClass">{{ arg.timeText }}</div>
                        <div :class="arg.titleClass">{{ arg.event.title }}</div>
                        <EventFamilyLines v-bind="familyOf(arg.event, arg.view.type)" />
                    </template>
                </template>
            </FullCalendar>
        </div>

        <!-- Tooltip -->
        <EventTooltip
            v-if="showTooltips"
            :event="tooltipEvent"
            :child-lines="tooltipChildLines"
            :x="tooltipX"
            :y="tooltipY"
            :visible="tooltipVisible"
        />
    </div>
</template>
