import { describe, expect, it } from 'vitest';
import { defineComponent } from 'vue';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { useEvents } from '../useEvents';
import en from '@/locales/en';
import es from '@/locales/es';

type Locale = 'es' | 'en';

function formattedIn(
    locale: Locale,
    format: (events: ReturnType<typeof useEvents>) => string
): string {
    let formatted = '';
    const Harness = defineComponent({
        setup() {
            formatted = format(useEvents());
            return {};
        },
        template: '<div />',
    });

    mount(Harness, {
        global: { plugins: [createI18n({ legacy: false, locale, messages: { es, en } })] },
    });

    // Intl separates the amount and the symbol with a no-break space
    return formatted.replace(/\s/g, ' ');
}

function formatPriceIn(locale: Locale, price: number | null): string {
    return formattedIn(locale, (events) => events.formatPrice(price));
}

function formatEventPriceIn(
    locale: Locale,
    memberPrice: number | null,
    nonMemberPrice: number | null
): string {
    return formattedIn(locale, (events) => events.formatEventPrice(memberPrice, nonMemberPrice));
}

describe('useEvents().formatPrice', () => {
    it('uses a decimal comma in Spanish', () => {
        expect(formatPriceIn('es', 23.6)).toBe('23,60 €');
    });

    it('follows the English format in English', () => {
        expect(formatPriceIn('en', 23.6)).toBe('€23.60');
    });

    it('says the event is free when there is no price', () => {
        expect(formatPriceIn('es', null)).toBe('Gratuito');
    });
});

describe('useEvents().formatEventPrice', () => {
    it('says just that the event is free only when both prices are missing', () => {
        expect(formatEventPriceIn('es', null, null)).toBe('Gratuito');
    });

    it('says the event is free for members when only non-members pay', () => {
        expect(formatEventPriceIn('es', null, 10)).toBe(
            'Precio socios: Gratuito · Precio no socios: 10,00 €'
        );
        expect(formatEventPriceIn('en', null, 10)).toBe(
            'Member price: Free · Non-member price: €10.00'
        );
    });

    it('shows both prices', () => {
        expect(formatEventPriceIn('es', 5, 8)).toBe(
            'Precio socios: 5,00 € · Precio no socios: 8,00 €'
        );
    });

    it('never says it is free for non-members when only the member price is set', () => {
        expect(formatEventPriceIn('es', 5, null)).toBe('Precio socios: 5,00 €');
    });
});

describe('useEvents().formatDateRange', () => {
    const range = (locale: Locale): string =>
        formattedIn(locale, (events) =>
            events.formatDateRange('2027-01-08T12:00:00Z', '2027-01-11T12:00:00Z')
        );

    it('joins several days of a month as Spanish does', () => {
        expect(range('es')).toBe('8-11 de enero de 2027');
    });

    it('leaves the Spanish preposition out in English', () => {
        expect(range('en')).toBe('8-11 January 2027');
    });
});
