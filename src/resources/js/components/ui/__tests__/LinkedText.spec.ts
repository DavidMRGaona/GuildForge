import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import LinkedText from '../LinkedText.vue';

describe('LinkedText', () => {
    it('links http and https addresses', () => {
        const wrapper = mount(LinkedText, {
            props: {
                lines: [
                    [
                        { text: 'https://example.test', href: 'https://example.test' },
                        { text: ' y ', href: null },
                        { text: 'HTTP://example.test/a', href: 'HTTP://example.test/a' },
                    ],
                ],
            },
        });

        expect(wrapper.findAll('a').map((link) => link.attributes('href'))).toEqual([
            'https://example.test',
            'HTTP://example.test/a',
        ]);
    });

    it('draws any other address as text, whatever the server sent', () => {
        const wrapper = mount(LinkedText, {
            props: {
                lines: [
                    [
                        { text: 'pulsa', href: 'javascript:alert(1)' },
                        { text: ' o ', href: null },
                        { text: 'escribe', href: 'mailto:ana@example.test' },
                    ],
                ],
            },
        });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.text()).toBe('pulsa o escribe');
    });
});
