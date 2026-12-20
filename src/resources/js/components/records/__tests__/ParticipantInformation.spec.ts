import { afterEach, describe, expect, it } from 'vitest';
import { enableAutoUnmount, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import ParticipantInformation from '../ParticipantInformation.vue';
import es from '@/locales/es';
import type { LinkedTextLines } from '@/types/linkedText';

enableAutoUnmount(afterEach);

const i18n = createI18n({ legacy: false, locale: 'es', messages: { es } });

function mountWith(props: {
    lines: LinkedTextLines;
    title?: string;
    headingLevel?: 2 | 3 | 4;
}): VueWrapper {
    return mount(ParticipantInformation, { props, global: { plugins: [i18n] } });
}

describe('ParticipantInformation', () => {
    it('draws nothing without lines', () => {
        const wrapper = mountWith({ lines: [] });

        expect(wrapper.find('section').exists()).toBe(false);
    });

    it('names the block and labels the section with its heading', () => {
        const wrapper = mountWith({ lines: [[{ text: 'Aula 3', href: null }]] });

        const heading = wrapper.get('h2');
        expect(heading.text()).toBe('Información para los inscritos');
        expect(wrapper.get('section').attributes('aria-labelledby')).toBe(heading.attributes('id'));
    });

    it('takes the module title and heading level', () => {
        const wrapper = mountWith({
            lines: [[{ text: 'Aula 3', href: null }]],
            title: 'Para quien juega',
            headingLevel: 3,
        });

        expect(wrapper.find('h2').exists()).toBe(false);
        expect(wrapper.get('h3').text()).toBe('Para quien juega');
    });

    it('leaves the heading out with an empty title, naming the section as the block', () => {
        const wrapper = mountWith({ lines: [[{ text: 'Aula 3', href: null }]], title: '' });

        expect(wrapper.find('h2').exists()).toBe(false);
        const section = wrapper.get('section');
        expect(section.attributes('aria-labelledby')).toBeUndefined();
        expect(section.attributes('aria-label')).toBe('Información para los inscritos');
    });

    it('keeps the left border primary over the grey of the other sides', () => {
        const wrapper = mountWith({ lines: [[{ text: 'Aula 3', href: null }]] });

        expect(wrapper.get('section').classes()).toContain('border-l-primary-500!');
    });

    it('draws lines, blank lines and links with nofollow, ugc and noopener', () => {
        const wrapper = mountWith({
            lines: [
                [{ text: 'Trae la lista impresa.', href: null }],
                [],
                [
                    { text: 'Normas: ', href: null },
                    { text: 'https://example.test/normas', href: 'https://example.test/normas' },
                ],
            ],
        });

        expect(wrapper.findAll('br')).toHaveLength(2);
        const link = wrapper.get('a');
        expect(link.attributes('href')).toBe('https://example.test/normas');
        expect(link.attributes('rel')).toBe('nofollow ugc noopener');
        expect(wrapper.text()).toContain('Trae la lista impresa.');
    });

    it('never draws what was written as HTML', () => {
        const wrapper = mountWith({
            lines: [
                [{ text: '<img src=x onerror="alert(1)"><script>alert(1)</script>', href: null }],
            ],
        });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('script').exists()).toBe(false);
        expect(wrapper.get('p').text()).toBe(
            '<img src=x onerror="alert(1)"><script>alert(1)</script>'
        );
    });
});
