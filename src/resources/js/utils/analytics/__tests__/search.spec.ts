import { beforeEach, describe, expect, it, vi } from 'vitest';

const recordUsageForPage = vi.fn();
vi.mock('../tracker', () => ({
    recordUsageForPage: (...args: unknown[]): void => {
        recordUsageForPage(...args);
    },
}));

const { lengthBucket, resultsBucket, trackSearch } = await import('../search');

describe('search usage', () => {
    beforeEach(() => {
        recordUsageForPage.mockClear();
    });

    it.each([
        [0, '0'],
        [1, '1'],
        [2, '2-5'],
        [5, '2-5'],
        [6, '6-20'],
        [20, '6-20'],
        [21, '21+'],
        [5000, '21+'],
    ])('puts %i results in %s', (total, bucket) => {
        expect(resultsBucket(total)).toBe(bucket);
    });

    it.each([
        [1, '1-2'],
        [2, '1-2'],
        [3, '3-5'],
        [5, '3-5'],
        [6, '6-10'],
        [10, '6-10'],
        [11, '11-20'],
        [20, '11-20'],
        [21, '21+'],
    ])('puts a query of %i characters in %s', (length, bucket) => {
        expect(lengthBucket(length)).toBe(bucket);
    });

    it('sends the scope, both ranges and the term the server let through', () => {
        trackSearch({ scope: 'events', term: 'dragones' }, 7, '  Dragones ');

        expect(recordUsageForPage).toHaveBeenCalledWith('Search/Index', 'core.search.performed', {
            scope: 'events',
            results_bucket: '6-20',
            length_bucket: '6-10',
            term: 'dragones',
        });
    });

    it('counts a search once however many times its page is restored', () => {
        window.sessionStorage.clear();
        const usage = { id: 'abc', scope: 'all', term: 'dragones' };

        trackSearch(usage, 3, 'dragones');
        trackSearch(usage, 3, 'dragones');
        trackSearch({ ...usage, id: 'def' }, 3, 'dragones');

        expect(recordUsageForPage).toHaveBeenCalledTimes(2);
    });

    it('does not count again after the document is reloaded in the same tab', async () => {
        window.sessionStorage.clear();
        trackSearch({ id: 'xyz', scope: 'all', term: null }, 3, 'dragones');
        vi.resetModules();
        const reloaded = await import('../search');

        reloaded.trackSearch({ id: 'xyz', scope: 'all', term: null }, 3, 'dragones');

        expect(recordUsageForPage).toHaveBeenCalledTimes(1);
    });

    it('sends no term when the server sent none', () => {
        trackSearch({ scope: 'all', term: null }, 0, 'ana@example.org');

        const data = recordUsageForPage.mock.calls[0]?.[2] as Record<string, unknown>;
        expect(data).toEqual({ scope: 'all', results_bucket: '0', length_bucket: '11-20' });
        expect(JSON.stringify(data)).not.toContain('ana@');
    });

    it('keeps a term longer than fifty characters from travelling', () => {
        trackSearch({ scope: 'all', term: 'a'.repeat(51) }, 3, 'abc');

        expect(recordUsageForPage.mock.calls[0]?.[2]).not.toHaveProperty('term');
    });

    it('sends nothing for an empty query', () => {
        trackSearch({ scope: 'all', term: null }, 3, '   ');

        expect(recordUsageForPage).not.toHaveBeenCalled();
    });
});
