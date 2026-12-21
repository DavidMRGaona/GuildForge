import { describe, expect, it } from 'vitest';
import type { CalendarEntry } from '@/types/models';
import {
    CALENDAR_EVENT_ORDER,
    childLines,
    nestedChildrenByParent,
    toFullCalendarEvents,
} from '../calendarEntries';

function entry(id: string, overrides: Partial<CalendarEntry> = {}): CalendarEntry {
    return {
        id,
        sourceType: 'event',
        sourceLabel: 'Eventos',
        color: 'primary',
        title: `Entry ${id}`,
        description: '',
        start: '2026-12-19T10:30:00+00:00',
        end: '2026-12-19T15:00:00+00:00',
        location: null,
        imagePublicId: null,
        url: `/eventos/${id}`,
        tags: [],
        parent: null,
        childGroups: [],
        ...overrides,
    };
}

function child(
    id: string,
    parentId: string,
    overrides: Partial<CalendarEntry> = {}
): CalendarEntry {
    return entry(id, {
        sourceType: 'game-table',
        sourceLabel: 'Partidas',
        color: 'accent',
        url: `/mesas/${id}`,
        parent: {
            sourceType: 'event',
            id: parentId,
            title: `Entry ${parentId}`,
            url: `/eventos/${parentId}`,
        },
        ...overrides,
    });
}

const groups = [{ sourceType: 'game-table', count: 2, label: '2 partidas', icon: 'dice' }];

describe('nestedChildrenByParent', () => {
    it('keys the children by the uid of a parent in the same set, in the order given', () => {
        const nested = nestedChildrenByParent([
            entry('gathering'),
            child('castle', 'gathering'),
            child('snow', 'gathering'),
        ]);

        expect([...nested.keys()]).toEqual(['event:gathering']);
        expect(nested.get('event:gathering')?.map((item) => item.id)).toEqual(['castle', 'snow']);
    });

    it('leaves out a child whose parent is not in the set', () => {
        expect(nestedChildrenByParent([child('castle', 'elsewhere')]).size).toBe(0);
    });

    it('never nests an entry inside itself', () => {
        const loop = entry('loop', {
            parent: { sourceType: 'event', id: 'loop', title: 'Loop', url: '/eventos/loop' },
        });

        expect(nestedChildrenByParent([loop]).size).toBe(0);
    });

    it('nests one level only', () => {
        const nested = nestedChildrenByParent([
            entry('gathering'),
            child('middle', 'gathering'),
            child('grandchild', 'middle', {
                parent: {
                    sourceType: 'game-table',
                    id: 'middle',
                    title: 'Middle',
                    url: '/mesas/middle',
                },
            }),
        ]);

        expect([...nested.keys()]).toEqual(['event:gathering']);
    });
});

describe('toFullCalendarEvents with families', () => {
    const entries = [
        entry('gathering'),
        entry('afternoon', { start: '2026-12-19T09:00:00+00:00' }),
        child('castle', 'gathering', { start: '2026-12-19T11:00:00+00:00' }),
        child('lonely', 'elsewhere'),
    ];

    it('draws the nested children inside their parent in the month grid', () => {
        const events = toFullCalendarEvents(entries, 'grid');

        expect(events.map((event) => event.id)).toEqual([
            'event:gathering',
            'event:afternoon',
            'game-table:lonely',
        ]);
    });

    it('lists each nested child right after its parent', () => {
        const events = toFullCalendarEvents(entries, 'list');
        const parentStart = Date.parse('2026-12-19T10:30:00+00:00');

        expect(events.map((event) => event.id)).toEqual([
            'event:gathering',
            'event:afternoon',
            'game-table:castle',
            'game-table:lonely',
        ]);
        expect(events[2]?.extendedProps).toEqual({
            familyStart: parentStart,
            familyRank: 1,
            isChild: true,
        });
        expect(events[0]?.extendedProps).toEqual({
            familyStart: parentStart,
            familyRank: 0,
            isChild: false,
        });
    });

    it('sorts by family before anything else', () => {
        expect(CALENDAR_EVENT_ORDER.slice(0, 2)).toEqual(['familyStart', 'familyRank']);
    });
});

describe('childLines', () => {
    const parent = entry('gathering', { childGroups: groups });
    const children = [
        child('castle', 'gathering', { title: 'Castle trouble' }),
        child('snow', 'gathering', {
            title: 'Snow quest',
            start: '2026-12-19T11:00:00+00:00',
            end: '2026-12-19T14:30:00+00:00',
        }),
    ];
    const timeRange = (item: CalendarEntry): string => `${item.start}→${item.end}`;
    const more = (count: number): string => `+${count} más`;

    it('counts the children per source on the whole calendar', () => {
        expect(childLines(parent, children, false, timeRange, more)).toEqual([
            { key: 'game-table', icon: 'dice', text: '2 partidas', shortText: '2' },
        ]);
    });

    it('names each of the person’s own children, with their time when it differs', () => {
        expect(childLines(parent, children, true, timeRange, more)).toEqual([
            { key: 'game-table:castle', icon: 'dice', text: 'Castle trouble' },
            {
                key: 'game-table:snow',
                icon: 'dice',
                text: 'Snow quest · 2026-12-19T11:00:00+00:00→2026-12-19T14:30:00+00:00',
            },
        ]);
    });

    it('names at most three of the person’s own children and counts the rest', () => {
        const many = ['a', 'b', 'c', 'd', 'e'].map((id) =>
            child(id, 'gathering', { title: `Table ${id}` })
        );

        expect(childLines(parent, many, true, timeRange, more)).toEqual([
            { key: 'game-table:a', icon: 'dice', text: 'Table a' },
            { key: 'game-table:b', icon: 'dice', text: 'Table b' },
            { key: 'game-table:c', icon: 'dice', text: 'Table c' },
            { key: 'more', icon: null, text: '+2 más', shortText: '+2' },
        ]);
        expect(childLines(parent, many.slice(0, 3), true, timeRange, more)).toHaveLength(3);
    });

    it('has nothing to say without children', () => {
        expect(childLines(entry('alone'), [], false, timeRange, more)).toEqual([]);
        expect(childLines(entry('alone'), [], true, timeRange, more)).toEqual([]);
    });
});
