<script setup lang="ts">
import { Calendar, CornerLeftUp, MapPin, Ticket } from '@lucide/vue';
import { computed, ref, useId, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import type { CalendarEntry } from '@/types/models';
import { buildCardImageUrl } from '@/utils/cloudinary';
import { eventTimeRange } from '@/utils/calendarTheme';
import { resolveCalendarMetaIcon } from '@/utils/icons';
import { useEvents } from '@/composables/useEvents';
import BaseButton from '@/components/ui/BaseButton.vue';
import AddToCalendarMenu from '@/components/calendar/AddToCalendarMenu.vue';
import TagList from '@/components/ui/TagList.vue';

interface Props {
    event: CalendarEntry | null;
    /** Entries drawn inside this one in the calendar, such as its game sessions (core#1044). */
    children?: CalendarEntry[];
    /** The entry this one hangs from, when the calendar has it on screen. */
    parentEntry?: CalendarEntry | null;
}

const props = withDefaults(defineProps<Props>(), {
    children: () => [],
    parentEntry: null,
});

const emit = defineEmits<{
    /** Show another entry of the same family in the panel. */
    select: [entry: CalendarEntry];
}>();

const { t, locale } = useI18n();
const { formatDateRange, formatPrice, getExcerpt } = useEvents();

const imageUrl = computed(() => buildCardImageUrl(props.event?.imagePublicId));

const isEventSource = computed(() => props.event?.sourceType === 'event');

const formattedDate = computed(() => {
    if (!props.event) return '';
    return formatDateRange(props.event.start, props.event.end ?? props.event.start);
});

const priceDisplay = computed(() => {
    if (!props.event) return '';

    const memberPrice = props.event.memberPrice ?? null;
    const nonMemberPrice = props.event.nonMemberPrice ?? null;

    if (memberPrice === null && nonMemberPrice === null) {
        return t('calendar.free');
    }

    const parts: string[] = [];
    if (memberPrice !== null) {
        parts.push(`${t('events.memberPrice')}: ${formatPrice(memberPrice)}`);
    }
    if (nonMemberPrice !== null) {
        parts.push(`${t('events.nonMemberPrice')}: ${formatPrice(nonMemberPrice)}`);
    }

    return parts.join(' / ');
});

const truncatedDescription = computed(() => {
    if (!props.event?.description) return '';
    return getExcerpt(props.event.description, 200);
});

const metaRows = computed(() => props.event?.meta ?? []);

/**
 * Hours and the source's own details of a child, on one line under its title.
 * The day is the parent's, so only the hours are said.
 */
const childSummary = (child: CalendarEntry): string =>
    [
        eventTimeRange(
            {
                allDay: false,
                start: new Date(child.start),
                end: child.end !== null ? new Date(child.end) : null,
            },
            locale.value
        ),
        ...(child.meta ?? []).map((row) => row.value),
    ]
        .filter((part) => part !== '')
        .join(' · ');

/**
 * Children listed before «Ver todas»: an event with twenty game sessions would
 * otherwise push the panel's buttons far below the screen (the panel is sticky).
 */
const FOLDED_CHILDREN = 5;
const showAllChildren = ref(false);
const childListId = useId();

const visibleChildren = computed(() =>
    showAllChildren.value ? props.children : props.children.slice(0, FOLDED_CHILDREN)
);

// Every entry opens folded, whatever the last one was left as
watch(
    () => (props.event ? `${props.event.sourceType}:${props.event.id}` : null),
    () => {
        showAllChildren.value = false;
    }
);

// Adding an entry that is already over to a personal calendar is of no use.
const calendarLinks = computed(() => {
    const entry = props.event;
    if (!entry?.calendarLinks) return null;
    return new Date(entry.end ?? entry.start).getTime() > Date.now() ? entry.calendarLinks : null;
});
</script>

<template>
    <div
        class="flex h-full flex-col rounded-lg border-default bg-surface p-4 shadow-sm dark:shadow-depth"
    >
        <!-- Empty state -->
        <div v-if="!event" class="flex flex-1 flex-col items-center justify-center text-center">
            <Calendar
                class="mx-auto h-12 w-12 text-neutral-300 dark:text-neutral-600"
                :stroke-width="1.5"
                aria-hidden="true"
            />
            <p class="mt-3 text-sm text-base-muted">
                {{ t('calendar.selectEvent') }}
            </p>
        </div>

        <!-- Event details -->
        <template v-else>
            <!-- Event image -->
            <div v-if="imageUrl" class="mb-4">
                <img
                    :src="imageUrl"
                    :alt="event.title"
                    class="h-40 w-full rounded-lg object-cover"
                />
            </div>

            <!-- Event content -->
            <div class="flex-1">
                <!-- Title -->
                <h3 class="text-lg font-semibold text-base-primary">
                    {{ event.title }}
                </h3>

                <!-- Tags -->
                <TagList
                    v-if="event.tags && event.tags.length > 0"
                    :tags="event.tags"
                    :linkable="false"
                    content-type="events"
                    class="mt-2"
                />

                <!-- Date -->
                <div class="mt-2 flex items-center text-sm text-base-secondary">
                    <Calendar class="mr-2 h-4 w-4 text-base-muted" aria-hidden="true" />
                    {{ formattedDate }}
                </div>

                <!-- Location -->
                <div
                    v-if="event.location"
                    class="mt-2 flex items-center text-sm text-base-secondary"
                >
                    <MapPin class="mr-2 h-4 w-4 text-base-muted" aria-hidden="true" />
                    {{ event.location }}
                </div>

                <!-- Source-provided rows (e.g. game system, players), rendered generically -->
                <div
                    v-for="row in metaRows"
                    :key="row.label"
                    class="mt-2 flex items-center text-sm text-base-secondary"
                >
                    <component
                        :is="resolveCalendarMetaIcon(row.icon)"
                        class="mr-2 h-4 w-4 shrink-0 text-base-muted"
                        :stroke-width="2"
                        aria-hidden="true"
                    />
                    <span>
                        <span class="text-base-muted">{{ row.label }}:</span>
                        {{ row.value }}
                    </span>
                </div>

                <!-- The entry it hangs from (core#1044): shown here when on screen, else its page -->
                <div v-if="event.parent" class="mt-2 flex items-center text-sm text-base-secondary">
                    <CornerLeftUp
                        class="mr-2 h-4 w-4 shrink-0 text-base-muted"
                        aria-hidden="true"
                    />
                    <span>
                        <span class="text-base-muted">{{ t('calendar.children.partOf') }}:</span>
                        <button
                            v-if="parentEntry"
                            type="button"
                            class="inline text-left font-medium text-primary underline underline-offset-2 hover:no-underline"
                            @click="emit('select', parentEntry)"
                        >
                            {{ event.parent.title }}
                        </button>
                        <Link
                            v-else
                            :href="event.parent.url"
                            class="font-medium text-primary underline underline-offset-2 hover:no-underline"
                        >
                            {{ event.parent.title }}
                        </Link>
                    </span>
                </div>

                <!-- Description -->
                <p v-if="truncatedDescription" class="mt-3 text-sm text-base-secondary">
                    {{ truncatedDescription }}
                </p>

                <!-- Children drawn inside it in the calendar (core#1044) -->
                <section v-if="children.length > 0" class="mt-4">
                    <h4 class="text-sm font-semibold text-base-primary">
                        {{ t('calendar.children.includes') }}
                    </h4>
                    <ul :id="childListId" class="mt-2 space-y-1">
                        <li
                            v-for="child in visibleChildren"
                            :key="`${child.sourceType}:${child.id}`"
                        >
                            <button
                                type="button"
                                class="w-full rounded-md px-2 py-1.5 text-left hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500"
                                @click="emit('select', child)"
                            >
                                <span class="block text-sm font-medium text-base-primary">
                                    {{ child.title }}
                                </span>
                                <span class="block text-xs text-base-secondary">
                                    {{ childSummary(child) }}
                                </span>
                            </button>
                        </li>
                    </ul>
                    <button
                        v-if="children.length > FOLDED_CHILDREN"
                        type="button"
                        data-testid="children-toggle"
                        class="mt-1 rounded-md px-2 py-1.5 text-sm font-medium text-primary hover:bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-500"
                        :aria-expanded="showAllChildren ? 'true' : 'false'"
                        :aria-controls="childListId"
                        @click="showAllChildren = !showAllChildren"
                    >
                        {{
                            showAllChildren
                                ? t('calendar.children.showFewer')
                                : t('calendar.children.showAll', { count: children.length })
                        }}
                    </button>
                </section>

                <!-- Pricing (events only; other activity types don't have core pricing) -->
                <div v-if="isEventSource && priceDisplay" class="mt-3 flex items-center text-sm">
                    <Ticket class="mr-2 h-4 w-4 text-base-muted" aria-hidden="true" />
                    <span class="text-base-secondary">{{ priceDisplay }}</span>
                </div>
            </div>

            <!-- Action button -->
            <div class="mt-4 space-y-2 pt-4 border-t border-default">
                <AddToCalendarMenu
                    v-if="calendarLinks"
                    :links="calendarLinks"
                    placement="top"
                    block
                    size="sm"
                />
                <Link :href="event.url" class="block">
                    <BaseButton variant="primary" size="sm" class="w-full">
                        {{ isEventSource ? t('calendar.viewEvent') : t('calendar.viewDetail') }}
                    </BaseButton>
                </Link>
            </div>
        </template>
    </div>
</template>
