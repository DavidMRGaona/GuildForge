import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, ref, type PropType, type Slots, type VNode } from 'vue';
import { createI18n } from 'vue-i18n';
import type { CalendarOptions, EventInput, EventSourceFuncInfo } from '@fullcalendar/vue3';
import EventCalendar from '../EventCalendar.vue';
import EventDetailPanel from '../EventDetailPanel.vue';
import EventFamilyLines from '../EventFamilyLines.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { CalendarEntry } from '@/types/models';

vi.mock('@inertiajs/vue3', () => ({
    router: { visit: vi.fn() },
    // Like Inertia's own Link: an `<a>` with the address
    Link: {
        name: 'InertiaLink',
        props: { href: { type: String, required: true } },
        setup(props: { href: string }, { slots }: { slots: Slots }) {
            return (): VNode => h('a', { href: props.href }, slots.default?.());
        },
    },
}));

/** Blocks the stub draws through the calendar's `eventContent` slot, as FullCalendar would. */
const drawnBlocks = ref<Record<string, unknown>[]>([]);

// FullCalendar itself is not rendered: the stub keeps the options it receives, draws
// `drawnBlocks` through the content slot and answers the few API calls the calendar makes
vi.mock('@fullcalendar/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@fullcalendar/vue3')>()),
    default: defineComponent({
        name: 'FullCalendar',
        props: { options: { type: Object as PropType<CalendarOptions>, required: true } },
        setup(props: { options: CalendarOptions }, { slots, expose }) {
            expose({
                getApi: () => ({
                    view: { type: props.options.initialView },
                    refetchEvents: (): void => undefined,
                }),
            });

            return (): VNode =>
                h(
                    'div',
                    { class: 'full-calendar-stub' },
                    drawnBlocks.value.map((arg) =>
                        h('div', { class: 'block' }, slots.eventContent?.(arg))
                    )
                );
        },
    }),
}));

let wrapper: VueWrapper | null = null;

function i18n(): ReturnType<typeof createI18n> {
    return createI18n({ legacy: false, locale: 'es', messages: { es, en } });
}

function entry(id: string, overrides: Partial<CalendarEntry> = {}): CalendarEntry {
    return {
        id,
        sourceType: 'event',
        sourceLabel: 'Eventos',
        color: 'primary',
        title: `Evento ${id}`,
        description: '',
        start: '2026-12-19T10:30:00+01:00',
        end: '2026-12-19T15:00:00+01:00',
        location: null,
        imagePublicId: null,
        url: `/eventos/${id}`,
        tags: [],
        parent: null,
        childGroups: [],
        ...overrides,
    };
}

function session(
    id: string,
    parentId: string,
    overrides: Partial<CalendarEntry> = {}
): CalendarEntry {
    return entry(id, {
        sourceType: 'game-table',
        sourceLabel: 'Partidas',
        color: 'accent',
        title: `Partida ${id}`,
        url: `/mesas/${id}`,
        parent: {
            sourceType: 'event',
            id: parentId,
            title: `Evento ${parentId}`,
            url: `/eventos/${parentId}`,
        },
        ...overrides,
    });
}

/** Runs the calendar's event source as FullCalendar would, answering with the given entries. */
async function loadEntries(mounted: VueWrapper, entries: CalendarEntry[]): Promise<EventInput[]> {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(JSON.stringify(entries), { status: 200 }))
    );
    const options = mounted
        .findComponent({ name: 'FullCalendar' })
        .props('options') as CalendarOptions;
    const events = options.events as (
        info: Pick<EventSourceFuncInfo, 'startStr' | 'endStr'>,
        success: (events: EventInput[]) => void,
        failure: (error: Error) => void
    ) => Promise<void>;
    let given: EventInput[] = [];

    await events(
        { startStr: '2026-12-01', endStr: '2027-01-01' },
        (loaded) => {
            given = loaded;
        },
        () => undefined
    );
    await flushPromises();

    return given;
}

/** What FullCalendar hands the content slot for a month block of the given entry. */
function monthBlock(item: CalendarEntry): Record<string, unknown> {
    return {
        event: { id: `${item.sourceType}:${item.id}`, title: item.title, extendedProps: {} },
        view: { type: 'dayGridMonth' },
        timeText: '',
    };
}

afterEach(() => {
    drawnBlocks.value = [];
    wrapper?.unmount();
    wrapper = null;
    vi.unstubAllGlobals();
});

describe('EventCalendar families', () => {
    const entries = [
        entry('gathering', {
            childGroups: [{ sourceType: 'game-table', count: 1, label: '1 partida', icon: 'dice' }],
        }),
        session('castle', 'gathering'),
    ];

    it('asks again on every view and orders families first', () => {
        wrapper = mount(EventCalendar, { global: { plugins: [i18n()] } });
        const options = wrapper
            .findComponent({ name: 'FullCalendar' })
            .props('options') as CalendarOptions;

        expect(options.lazyFetching).toBe(false);
        expect(options.eventOrder).toEqual([
            'familyStart',
            'familyRank',
            'start',
            '-duration',
            'allDay',
            'title',
        ]);
    });

    it('draws the children inside their parent in the month', async () => {
        wrapper = mount(EventCalendar, { global: { plugins: [i18n()] } });

        const events = await loadEntries(wrapper, entries);

        expect(events.map((event) => event.id)).toEqual(['event:gathering']);
    });

    it('keeps the counts of the entries on screen until the personal ones arrive', async () => {
        const gathering = entry('gathering', {
            childGroups: [
                { sourceType: 'game-table', count: 2, label: '2 partidas', icon: 'dice' },
            ],
        });
        wrapper = mount(EventCalendar, { global: { plugins: [i18n()] } });
        await loadEntries(wrapper, [
            gathering,
            session('castle', 'gathering'),
            session('dungeon', 'gathering'),
        ]);
        drawnBlocks.value = [monthBlock(gathering)];

        // Switched on: the public entries are still the ones drawn
        await wrapper.setProps({ onlyMine: true });

        expect(wrapper.findAll('.calendar-event-child-text').map((item) => item.text())).toEqual([
            '2 partidas',
        ]);

        await loadEntries(wrapper, [gathering, session('castle', 'gathering')]);

        expect(wrapper.findAll('.calendar-event-child-text').map((item) => item.text())).toEqual([
            'Partida castle',
        ]);
    });

    it('lists the children as rows of their own', async () => {
        wrapper = mount(EventCalendar, {
            props: { initialView: 'list' },
            global: { plugins: [i18n()] },
        });

        const events = await loadEntries(wrapper, entries);

        expect(events.map((event) => event.id)).toEqual(['event:gathering', 'game-table:castle']);
        expect(events[1]?.extendedProps).toMatchObject({ familyRank: 1, isChild: true });
    });
});

describe('EventFamilyLines', () => {
    it('says where an entry happens when its parent is not on screen', () => {
        wrapper = mount(EventFamilyLines, {
            props: { parentTitle: 'Rol navideño' },
            global: { plugins: [i18n()] },
        });

        expect(wrapper.get('.calendar-event-parent').text()).toBe('en Rol navideño');
        expect(wrapper.find('ul').exists()).toBe(false);
    });

    it('lists the lines for the children, as text', () => {
        wrapper = mount(EventFamilyLines, {
            props: {
                lines: [
                    { key: 'game-table', icon: 'dice', text: '2 partidas' },
                    { key: 'other', icon: null, text: '<b>1 actividad</b>' },
                ],
            },
            global: { plugins: [i18n()] },
        });

        const items = wrapper.findAll('li');
        expect(items.map((item) => item.get('.calendar-event-child-text').text())).toEqual([
            '2 partidas',
            '<b>1 actividad</b>',
        ]);
        expect(items[0]?.find('svg').exists()).toBe(true);
        expect(items[1]?.find('svg').exists()).toBe(false);
        expect(wrapper.find('b').exists()).toBe(false);
    });

    it('keeps a short form for narrow calendars, hidden from screen readers', () => {
        wrapper = mount(EventFamilyLines, {
            props: {
                lines: [
                    { key: 'game-table', icon: 'dice', text: '20 partidas', shortText: '20' },
                    { key: 'game-table:castle', icon: 'dice', text: 'Partida castle' },
                ],
            },
            global: { plugins: [i18n()] },
        });

        const [counted, named] = wrapper.findAll('li');
        expect(counted?.get('.calendar-event-child-short').text()).toBe('20');
        expect(counted?.get('.calendar-event-child-short').attributes('aria-hidden')).toBe('true');
        expect(counted?.classes()).toContain('calendar-event-child--short');
        expect(named?.find('.calendar-event-child-short').exists()).toBe(false);
        expect(named?.classes()).not.toContain('calendar-event-child--short');
    });

    it('draws nothing without a family', () => {
        wrapper = mount(EventFamilyLines, { global: { plugins: [i18n()] } });

        expect(wrapper.text()).toBe('');
    });
});

describe('EventDetailPanel families', () => {
    it('lists the children and shows one when it is chosen', async () => {
        const child = session('castle', 'gathering', {
            meta: [{ icon: 'dice', label: 'Sistema', value: 'Pathfinder' }],
        });
        wrapper = mount(EventDetailPanel, {
            props: { event: entry('gathering'), children: [child] },
            global: { plugins: [i18n()] },
        });

        expect(wrapper.text()).toContain('Incluye');
        const button = wrapper.get('section button');
        expect(button.text()).toContain('Partida castle');
        expect(button.text()).toContain('Pathfinder');

        await button.trigger('click');

        expect(wrapper.emitted('select')).toEqual([[child]]);
    });

    it('shows the first five children and the rest on demand', async () => {
        const children = Array.from({ length: 20 }, (_, index) =>
            session(`t${index + 1}`, 'gathering')
        );
        wrapper = mount(EventDetailPanel, {
            props: { event: entry('gathering'), children },
            global: { plugins: [i18n()] },
        });

        expect(wrapper.findAll('section li')).toHaveLength(5);
        const toggle = wrapper.get('[data-testid="children-toggle"]');
        expect(toggle.text()).toBe('Ver todas (20)');
        expect(toggle.attributes('aria-expanded')).toBe('false');

        await toggle.trigger('click');

        expect(wrapper.findAll('section li')).toHaveLength(20);
        expect(toggle.text()).toBe('Ver menos');
        expect(toggle.attributes('aria-expanded')).toBe('true');

        // Another entry starts folded again
        await wrapper.setProps({ event: entry('market'), children });

        expect(wrapper.findAll('section li')).toHaveLength(5);
    });

    it('offers no toggle for five children or fewer', () => {
        const children = Array.from({ length: 5 }, (_, index) =>
            session(`t${index + 1}`, 'gathering')
        );
        wrapper = mount(EventDetailPanel, {
            props: { event: entry('gathering'), children },
            global: { plugins: [i18n()] },
        });

        expect(wrapper.findAll('section li')).toHaveLength(5);
        expect(wrapper.find('[data-testid="children-toggle"]').exists()).toBe(false);
    });

    it('goes back to a parent on screen without leaving the calendar', async () => {
        const parent = entry('gathering');
        wrapper = mount(EventDetailPanel, {
            props: { event: session('castle', 'gathering'), parentEntry: parent },
            global: { plugins: [i18n()] },
        });

        expect(wrapper.text()).toContain('Dentro de:');
        await wrapper.get('button').trigger('click');

        expect(wrapper.emitted('select')).toEqual([[parent]]);
    });

    it('links to a parent that is not on screen', () => {
        wrapper = mount(EventDetailPanel, {
            props: { event: session('castle', 'gathering') },
            global: { plugins: [i18n()] },
        });

        expect(wrapper.find('a[href="/eventos/gathering"]').text()).toBe('Evento gathering');
        expect(wrapper.find('section').exists()).toBe(false);
    });
});
