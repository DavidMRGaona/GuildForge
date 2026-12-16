import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { createPinia, setActivePinia } from 'pinia';
import TagFilter from '../TagFilter.vue';
import en from '@/locales/en';
import es from '@/locales/es';

const visit = vi.fn<(url: string) => void>();
vi.mock('@inertiajs/vue3', () => ({
    router: { visit: (url: string): void => visit(url) },
}));

const trackFilter = vi.fn<(key: string, value: string | null) => void>();
vi.mock('@/utils/analytics', () => ({
    trackFilter: (key: string, value: string | null): void => trackFilter(key, value),
}));

const tags = [
    { id: '1', name: 'Torneo', slug: 'torneo', color: '#aa3333', parentId: null },
    { id: '2', name: 'Campaña', slug: 'campana', color: '#3333aa', parentId: null },
];

function mountFilter(currentTags: string[] = []): ReturnType<typeof mount> {
    return mount(TagFilter, {
        props: { tags, currentTags, basePath: '/eventos' },
        global: { plugins: [createI18n({ legacy: false, locale: 'es', messages: { es, en } })] },
    });
}

describe('TagFilter', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        trackFilter.mockClear();
        visit.mockClear();
    });

    it('tells analytics the tag chosen, once, and still visits', async () => {
        const buttons = mountFilter().findAll('button');

        await buttons[1]?.trigger('click');

        expect(trackFilter.mock.calls).toEqual([['tag', 'torneo']]);
        expect(visit).toHaveBeenCalledWith('/eventos?tags=torneo');
    });

    it('tells analytics the filter was cleared when the last tag is taken off', async () => {
        const buttons = mountFilter(['torneo']).findAll('button');

        await buttons[1]?.trigger('click');

        expect(trackFilter.mock.calls).toEqual([['tag', null]]);
    });

    it('says nothing when a tag is taken off and others remain', async () => {
        const buttons = mountFilter(['torneo', 'campana']).findAll('button');

        await buttons[1]?.trigger('click');

        expect(trackFilter).not.toHaveBeenCalled();
    });

    it('tells analytics «clear» only when there was something to clear', async () => {
        await mountFilter().findAll('button')[0]?.trigger('click');
        expect(trackFilter).not.toHaveBeenCalled();

        await mountFilter(['torneo']).findAll('button')[0]?.trigger('click');
        expect(trackFilter.mock.calls).toEqual([['tag', null]]);
    });
});
