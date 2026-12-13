import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import MessageLines from '../MessageLines.vue';

describe('MessageLines', () => {
    it('draws markup typed in a message as text, never as HTML', () => {
        const wrapper = mount(MessageLines, {
            props: {
                lines: [[{ text: '<img src=x onerror="alert(1)"><b>negrita</b>', href: null }]],
            },
        });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('b').exists()).toBe(false);
        expect(wrapper.text()).toContain('<img src=x onerror="alert(1)"><b>negrita</b>');
    });

    it('opens links apart with nofollow ugc noopener', () => {
        const wrapper = mount(MessageLines, {
            props: {
                lines: [
                    [
                        { text: 'Mira ', href: null },
                        { text: 'https://example.org/mapa', href: 'https://example.org/mapa' },
                    ],
                ],
            },
        });

        const link = wrapper.get('a');
        expect(link.attributes('href')).toBe('https://example.org/mapa');
        expect(link.attributes('rel')).toBe('nofollow ugc noopener');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.text()).toBe('https://example.org/mapa');
    });

    it('keeps line breaks and splits paragraphs at blank lines', () => {
        const wrapper = mount(MessageLines, {
            props: {
                lines: [
                    [{ text: 'Hola', href: null }],
                    [{ text: '¿Vienes?', href: null }],
                    [],
                    [{ text: 'Un saludo', href: null }],
                ],
            },
        });

        const paragraphs = wrapper.findAll('p');
        expect(paragraphs).toHaveLength(2);
        expect(paragraphs[0]?.findAll('br')).toHaveLength(1);
        expect(paragraphs[1]?.text()).toBe('Un saludo');
    });
});
