import { afterEach, describe, expect, it } from 'vitest';
import { enableAutoUnmount, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import BotBadge from '../BotBadge.vue';
import en from '@/locales/en';
import es from '@/locales/es';

enableAutoUnmount(afterEach);

function mountBadge(size?: 'sm' | 'md', locale: 'es' | 'en' = 'es'): VueWrapper {
    const i18n = createI18n({ legacy: false, locale, messages: { es, en } });

    return mount(BotBadge, {
        props: size === undefined ? {} : { size },
        global: { plugins: [i18n] },
    });
}

describe('BotBadge', () => {
    it('says «Bot» in Spanish and in English', () => {
        expect(mountBadge().text()).toBe('Bot');
        expect(mountBadge('sm', 'en').text()).toBe('Bot');
    });

    it('is plain text: no link, no button and nothing focusable', () => {
        const wrapper = mountBadge('md');

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.find('[tabindex]').exists()).toBe(false);
    });

    it('keeps the icon out of the accessible name', () => {
        const icon = mountBadge().find('svg');

        expect(icon.exists()).toBe(true);
        expect(icon.attributes('aria-hidden')).toBe('true');
    });

    it('is small by default, for a post header or a list row', () => {
        const small = mountBadge().get('[data-bot-badge]');
        const medium = mountBadge('md').get('[data-bot-badge]');

        expect(small.classes()).toContain('text-xs');
        expect(medium.classes()).toContain('text-sm');
        expect(medium.classes()).not.toContain('text-xs');
    });
});
