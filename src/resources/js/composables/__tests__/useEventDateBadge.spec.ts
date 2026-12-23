import { describe, expect, it } from 'vitest';
import { useEventDateBadge } from '../useEventDateBadge';

describe('useEventDateBadge', () => {
    it.each([
        ['es', 'ENE'],
        ['es-ES', 'ENE'],
        ['en', 'JAN'],
        ['en-GB', 'JAN'],
    ])('abbreviates the month in the language of %j', (locale, month) => {
        expect(useEventDateBadge(locale).getDateBadge('2027-01-08T12:00:00Z')).toEqual({
            day: '8',
            month,
        });
    });
});
