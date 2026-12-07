<script setup lang="ts">
import { Calendar, ChevronLeft, Clock, Download, MapPin, Ticket, UserRound } from '@lucide/vue';
import { computed, useTemplateRef } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import type { AddToCalendarLinks, Event } from '@/types/models';
import AddToCalendarMenu from '@/components/calendar/AddToCalendarMenu.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import TagBadge from '@/components/ui/TagBadge.vue';
import TagList from '@/components/ui/TagList.vue';
import { useEvents } from '@/composables/useEvents';
import { useTags } from '@/composables/useTags';
import { useRoutes } from '@/composables/useRoutes';
import { buildHeroImageUrl } from '@/utils/cloudinary';
import ModuleSlot from '@/components/layout/ModuleSlot.vue';
import { useFitsViewportHeight } from '@/composables/useFitsViewportHeight';

interface Props {
    event: Event;
    calendarLinks?: AddToCalendarLinks | null;
    /** Who proposed the event, when the setting shows it (core#579). */
    proposedBy?: string | null;
}

const props = withDefaults(defineProps<Props>(), { calendarLinks: null, proposedBy: null });

const { t } = useI18n();
const { formatDateRange, formatSchedule, formatPrice, isUpcoming } = useEvents();
const routes = useRoutes();

const heroImageUrl = computed(() => buildHeroImageUrl(props.event.imagePublicId));

const { categoryTag, additionalTags, hasTags } = useTags(computed(() => props.event.tags));

// The side column sticks 1.5rem below the top of the window: it needs that room above and below
const STICKY_MARGIN_PX = 48;
const aside = useTemplateRef<HTMLElement>('aside');
const asideFits = useFitsViewportHeight(aside, STICKY_MARGIN_PX);
</script>

<template>
    <div class="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:max-w-6xl lg:px-8">
        <div class="mb-6">
            <Link
                :href="routes.events.index"
                class="inline-flex items-center text-sm text-base-muted hover:text-base-primary focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 dark:focus:ring-offset-page"
            >
                <ChevronLeft class="mr-1 h-4 w-4" aria-hidden="true" />
                {{ t('common.back') }}
            </Link>
        </div>

        <!-- overflow-clip, not overflow-hidden: a scroll container would stop the side column sticking -->
        <article class="overflow-clip rounded-lg bg-surface shadow dark:shadow-depth">
            <img
                v-if="heroImageUrl"
                :src="heroImageUrl"
                :alt="props.event.title"
                class="h-48 w-full object-cover sm:h-64 md:h-80 lg:h-96"
            />
            <div
                v-else
                class="flex h-48 w-full items-center justify-center bg-gradient-to-br from-primary-400 to-primary-600 sm:h-64 md:h-80 lg:h-96"
            >
                <Calendar class="h-24 w-24 text-white/50" aria-hidden="true" />
            </div>

            <div class="p-6 sm:p-8">
                <div class="mb-4 flex items-center gap-2">
                    <span
                        v-if="isUpcoming(props.event)"
                        class="rounded-full bg-success-light px-3 py-1 text-sm font-medium text-success"
                    >
                        {{ t('events.upcoming') }}
                    </span>
                    <span
                        v-else
                        class="rounded-full bg-neutral-100 px-3 py-1 text-sm font-medium text-neutral-800 dark:bg-neutral-700 dark:text-neutral-300"
                    >
                        {{ t('events.past') }}
                    </span>
                </div>

                <h1 class="mb-4 text-3xl font-bold text-base-primary sm:text-4xl">
                    {{ props.event.title }}
                </h1>

                <!-- Tags -->
                <div v-if="hasTags" class="mb-4 flex flex-wrap items-center gap-2">
                    <TagBadge
                        v-if="categoryTag"
                        :tag="categoryTag"
                        variant="category"
                        content-type="events"
                    />
                    <TagList
                        v-if="additionalTags.length"
                        :tags="additionalTags"
                        content-type="events"
                    />
                </div>

                <div
                    data-testid="event-details"
                    class="mb-6 flex flex-col gap-3 text-base-secondary sm:flex-row sm:flex-wrap sm:gap-x-6"
                >
                    <div class="flex items-center">
                        <span class="sr-only">{{ t('events.date') }}:</span>
                        <Calendar class="mr-2 h-5 w-5 text-primary" aria-hidden="true" />
                        <span>{{
                            formatDateRange(props.event.startDate, props.event.endDate)
                        }}</span>
                    </div>

                    <div class="flex items-center">
                        <span class="sr-only">{{ t('events.schedule') }}:</span>
                        <Clock class="mr-2 h-5 w-5 text-primary" aria-hidden="true" />
                        <span>{{
                            formatSchedule(props.event.startDate, props.event.endDate)
                        }}</span>
                    </div>

                    <div v-if="props.event.location" class="flex items-center">
                        <span class="sr-only">{{ t('events.location') }}:</span>
                        <MapPin class="mr-2 h-5 w-5 text-primary" aria-hidden="true" />
                        <span>{{ props.event.location }}</span>
                    </div>

                    <div
                        v-if="proposedBy"
                        data-testid="event-proposed-by"
                        class="flex items-center"
                    >
                        <UserRound class="mr-2 h-5 w-5 text-primary" aria-hidden="true" />
                        <span>{{ t('proposals.proposedBy', { name: proposedBy }) }}</span>
                    </div>

                    <div class="flex items-center">
                        <span class="sr-only">{{ t('events.pricing') }}:</span>
                        <Ticket class="mr-2 h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                        <span v-if="props.event.memberPrice !== null">
                            {{ t('events.memberPrice') }}:
                            {{ formatPrice(props.event.memberPrice) }}
                            <template v-if="props.event.nonMemberPrice !== null">
                                · {{ t('events.nonMemberPrice') }}:
                                {{ formatPrice(props.event.nonMemberPrice) }}
                            </template>
                        </span>
                        <span v-else>{{ t('events.free') }}</span>
                    </div>
                </div>

                <!--
                    One column on phones and tablets (the description, then the actions: what the event
                    is before signing up); from lg the actions move to a side column, which stays in
                    view while scrolling only when it fits the window (a taller sticky column would
                    hide its bottom)
                -->
                <div class="lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start lg:gap-10">
                    <!--
                        SECURITY: v-html is used to render rich text content from the event.
                        Content is sanitized server-side via SanitizesHtml trait (HTMLPurifier).
                        @see App\Infrastructure\Factories\EloquentResponseDTOFactory
                    -->
                    <!-- eslint-disable vue/no-v-html -->
                    <div
                        class="prose mb-6 max-w-none dark:prose-invert lg:col-start-1 lg:row-start-1 lg:mb-0"
                        v-html="props.event.description"
                    />
                    <!-- eslint-enable vue/no-v-html -->

                    <div
                        ref="aside"
                        data-testid="event-aside"
                        class="lg:col-start-2 lg:row-start-1"
                        :class="{ 'lg:sticky lg:top-6': asideFits }"
                    >
                        <!-- Module slot for event actions (e.g., registration button). The page,
                             not each module, spaces them: a column with one gap, every action as
                             wide as the column, and a module that draws nothing leaves no gap -->
                        <div
                            data-testid="event-detail-actions"
                            class="mb-6 flex flex-col gap-3 empty:hidden [&>[data-slot-key]:empty]:hidden"
                        >
                            <ModuleSlot name="event-detail-actions" />

                            <!-- Secondary action: after signing up, not before; same gap as the rest -->
                            <AddToCalendarMenu
                                v-if="props.calendarLinks && isUpcoming(props.event)"
                                :links="props.calendarLinks"
                                block
                            />
                        </div>

                        <!-- Download links -->
                        <div
                            v-if="props.event.downloadLinks.length > 0"
                            class="mb-6 rounded-lg border border-default p-4"
                        >
                            <h3 class="mb-3 font-semibold text-base-primary">
                                {{ t('events.downloads') }}
                            </h3>
                            <ul class="space-y-3">
                                <li v-for="(link, index) in props.event.downloadLinks" :key="index">
                                    <a
                                        :href="link.url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="group flex items-start gap-3"
                                    >
                                        <Download
                                            class="mt-0.5 h-5 w-5 shrink-0 text-primary group-hover:text-primary-700"
                                            aria-hidden="true"
                                        />
                                        <div>
                                            <span
                                                class="font-medium text-primary group-hover:text-primary-700 group-hover:underline"
                                            >
                                                {{ link.label }}
                                            </span>
                                            <p
                                                v-if="link.description"
                                                class="text-sm text-base-muted"
                                            >
                                                {{ link.description }}
                                            </p>
                                        </div>
                                    </a>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!--
                    Conversation about the event, filled by a forum module: full width, since the
                    side column is too narrow to read or write in. The slot leaves a wrapper even
                    when the module draws nothing, so the margin applies only while it has content
                -->
                <div data-testid="event-discussion" class="has-[[data-slot-key]:not(:empty)]:mt-8">
                    <ModuleSlot
                        name="subject-discussion"
                        :props="{ subjectType: 'event', subjectId: props.event.id }"
                    />
                </div>

                <div class="mt-8 border-t border-default pt-6">
                    <Link :href="routes.events.index">
                        <BaseButton variant="primary">
                            {{ t('events.viewAll') }}
                        </BaseButton>
                    </Link>
                </div>
            </div>
        </article>
    </div>
</template>
