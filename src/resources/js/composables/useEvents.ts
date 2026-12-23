import { useI18n } from 'vue-i18n';
import type { Event } from '@/types/models';
import { stripHtml } from '@/utils/html';
import { VENUE_TIMEZONE, venueDayKey } from '@/utils/datetime';

interface UseEventsReturn {
    formatEventDate: (dateString: string) => string;
    formatDateRange: (startDate: string, endDate: string) => string;
    formatEventTime: (dateString: string) => string;
    formatTimeRange: (startDate: string, endDate: string) => string;
    formatSchedule: (startDate: string, endDate: string) => string;
    formatPrice: (price: number | null) => string;
    formatEventPrice: (memberPrice: number | null, nonMemberPrice: number | null) => string;
    isUpcoming: (event: Event) => boolean;
    getExcerpt: (description: string, maxLength?: number) => string;
    upcomingEvents: (events: Event[]) => Event[];
    pastEvents: (events: Event[]) => Event[];
}

export function useEvents(): UseEventsReturn {
    const { locale, t } = useI18n();
    function formatEventDate(dateString: string): string {
        const date = new Date(dateString);
        return date.toLocaleDateString(locale.value, {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            timeZone: VENUE_TIMEZONE,
        });
    }

    function formatDateRange(startDate: string, endDate: string): string {
        const start = new Date(startDate);
        const end = new Date(endDate);
        const startDay = venueDayKey(start);
        const endDay = venueDayKey(end);

        if (startDay === endDay) {
            // Single day: "15 de enero de 2026"
            return start.toLocaleDateString(locale.value, {
                day: 'numeric',
                month: 'long',
                year: 'numeric',
                timeZone: VENUE_TIMEZONE,
            });
        }

        // Multi-day same month: "15-17 de enero de 2026" in Spanish, "15-17 January 2026" in English
        if (startDay.slice(0, 7) === endDay.slice(0, 7)) {
            const firstDayNumber = Number(startDay.slice(8));
            const lastDayNumber = Number(endDay.slice(8));
            return t('events.dayRange', {
                first: firstDayNumber,
                last: lastDayNumber,
                month: start.toLocaleDateString(locale.value, {
                    month: 'long',
                    year: 'numeric',
                    timeZone: VENUE_TIMEZONE,
                }),
            });
        }

        // Multi-day different months: "15 ene - 2 feb 2026"
        const formatShort = (d: Date): string =>
            d.toLocaleDateString(locale.value, {
                day: 'numeric',
                month: 'short',
                timeZone: VENUE_TIMEZONE,
            });
        return `${formatShort(start)} - ${formatShort(end)} ${endDay.slice(0, 4)}`;
    }

    function formatEventTime(dateString: string): string {
        // "18:00"
        return new Date(dateString).toLocaleTimeString(locale.value, {
            hour: '2-digit',
            minute: '2-digit',
            timeZone: VENUE_TIMEZONE,
        });
    }

    function isSingleDay(startDate: string, endDate: string): boolean {
        return venueDayKey(new Date(startDate)) === venueDayKey(new Date(endDate));
    }

    function formatTimeRange(startDate: string, endDate: string): string {
        // Single day: "18:00 – 22:00"
        if (isSingleDay(startDate, endDate)) {
            return `${formatEventTime(startDate)} – ${formatEventTime(endDate)}`;
        }

        // Multi-day: "18:00", the days are already in the date range
        return formatEventTime(startDate);
    }

    function formatSchedule(startDate: string, endDate: string): string {
        if (isSingleDay(startDate, endDate)) {
            return formatTimeRange(startDate, endDate);
        }

        // Multi-day: "15 ene, 18:00 – 17 ene, 14:00"
        const formatDayAndTime = (dateString: string): string =>
            `${new Date(dateString).toLocaleDateString(locale.value, {
                day: 'numeric',
                month: 'short',
                timeZone: VENUE_TIMEZONE,
            })}, ${formatEventTime(dateString)}`;
        return `${formatDayAndTime(startDate)} – ${formatDayAndTime(endDate)}`;
    }

    function formatPrice(price: number | null): string {
        if (price === null) return t('events.free');
        // Decimal separator and symbol position follow the page language
        return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'EUR' }).format(
            price
        );
    }

    /**
     * What an event costs, wherever it is shown. No member price means free for members, but no
     * non-member price is only left out: it may be a members-only event, so it never says free.
     */
    function formatEventPrice(memberPrice: number | null, nonMemberPrice: number | null): string {
        if (memberPrice === null && nonMemberPrice === null) return t('events.free');

        const parts = [`${t('events.memberPrice')}: ${formatPrice(memberPrice)}`];
        if (nonMemberPrice !== null) {
            parts.push(`${t('events.nonMemberPrice')}: ${formatPrice(nonMemberPrice)}`);
        }

        return parts.join(' · ');
    }

    function isUpcoming(event: Event): boolean {
        const startDate = new Date(event.startDate);
        const now = new Date();
        return startDate > now;
    }

    function getExcerpt(description: string, maxLength = 150): string {
        const cleanText = stripHtml(description);
        if (cleanText.length <= maxLength) {
            return cleanText;
        }
        return cleanText.slice(0, maxLength).trim() + '...';
    }

    function upcomingEvents(events: Event[]): Event[] {
        return events
            .filter((event) => isUpcoming(event))
            .sort((a, b) => new Date(a.startDate).getTime() - new Date(b.startDate).getTime());
    }

    function pastEvents(events: Event[]): Event[] {
        return events
            .filter((event) => !isUpcoming(event))
            .sort((a, b) => new Date(b.startDate).getTime() - new Date(a.startDate).getTime());
    }

    return {
        formatEventDate,
        formatDateRange,
        formatEventTime,
        formatTimeRange,
        formatSchedule,
        formatPrice,
        formatEventPrice,
        isUpcoming,
        getExcerpt,
        upcomingEvents,
        pastEvents,
    };
}
