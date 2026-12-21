import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import EventDetailPanel from '../EventDetailPanel.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { CalendarEntry } from '@/types/models';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

let wrapper: VueWrapper | null = null;

function panelText(overrides: Partial<CalendarEntry>): string {
    const event: CalendarEntry = {
        id: '1',
        sourceType: 'event',
        sourceLabel: 'Eventos',
        color: 'primary',
        title: 'Evento de ejemplo',
        description: '',
        start: '2026-12-19T10:30:00+01:00',
        end: '2026-12-19T15:00:00+01:00',
        location: null,
        imagePublicId: null,
        url: '/eventos/evento-de-ejemplo',
        tags: [],
        parent: null,
        childGroups: [],
        ...overrides,
    };
    wrapper = mount(EventDetailPanel, {
        props: { event },
        global: {
            plugins: [createI18n({ legacy: false, locale: 'es', messages: { es, en } })],
        },
    });

    // Intl separates the amount and the symbol with a no-break space
    return wrapper.text().replace(/\s/g, ' ');
}

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
});

describe('EventDetailPanel pricing', () => {
    it('says the event is free for members when only non-members pay', () => {
        expect(panelText({ memberPrice: null, nonMemberPrice: 10 })).toContain(
            'Precio socios: Gratuito · Precio no socios: 10,00 €'
        );
    });

    it('reads prices left out of the entry as missing', () => {
        const text = panelText({});

        expect(text).toContain('Gratuito');
        expect(text).not.toContain('Precio');
    });

    it('shows no price for other kinds of activity', () => {
        expect(panelText({ sourceType: 'game-table' })).not.toContain('Gratuito');
    });
});
