import { mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { describe, expect, it, vi } from 'vitest';
import { createI18n } from 'vue-i18n';
import es from '@/locales/es';
import type { Article, ArticleAuthor } from '@/types/models';
import Show from '../Show.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: (): object => ({ props: {} }),
}));

vi.mock('@/utils/cloudinary', () => ({
    buildHeroImageUrl: (): null => null,
    buildAvatarUrl: (id: string | null): string | null =>
        id === null ? null : `https://img.example/${id}`,
}));

function mountSignedBy(author: ArticleAuthor): ReturnType<typeof mount> {
    const article: Article = {
        id: 'a1',
        title: 'Crónica',
        slug: 'cronica',
        content: '<p>Texto</p>',
        excerpt: null,
        featuredImagePublicId: null,
        isPublished: true,
        publishedAt: '2027-01-08T18:00:00+01:00',
        author,
        createdAt: '2027-01-08T18:00:00+01:00',
        updatedAt: '2027-01-08T18:00:00+01:00',
        tags: [],
    };

    return mount(Show, {
        props: { article },
        global: {
            plugins: [createPinia(), createI18n({ legacy: false, locale: 'es', messages: { es } })],
        },
    });
}

describe('article page: who signs it', () => {
    it("shows the author's public name and picture", () => {
        const wrapper = mountSignedBy({ displayName: 'Ana', avatarPublicId: 'avatars/ana' });

        expect(wrapper.text()).toContain('Ana');
        expect(wrapper.get('img[alt="Ana"]').attributes('src')).toBe(
            'https://img.example/avatars/ana'
        );
    });

    it("shows the site's name with its initial when there is no picture", () => {
        const wrapper = mountSignedBy({ displayName: 'Example Guild', avatarPublicId: null });

        expect(wrapper.text()).toContain('Example Guild');
        expect(wrapper.get('span.text-sm.font-medium').text()).toBe('E');
        expect(wrapper.find('img[alt="Example Guild"]').exists()).toBe(false);
    });
});
