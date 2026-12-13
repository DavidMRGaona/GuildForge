import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import PeoplePicker from '../PeoplePicker.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import { PEOPLE_SEARCH_DELAY_MS } from '@/composables/usePeopleSearch';
import type { MessagingPerson } from '@/types/messaging';

const LUIS: MessagingPerson = {
    name: 'Luis',
    avatarUrl: null,
    handle: 'luis',
    profileUrl: '/miembros/luis',
    erased: false,
};

let fetchMock: ReturnType<typeof vi.fn>;

function mountPicker(props: Record<string, unknown> = {}): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(PeoplePicker, {
        props: { max: 9, modelValue: [], ...props },
        global: { plugins: [i18n] },
        attachTo: document.body,
    });
}

describe('PeoplePicker', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock = vi.fn().mockResolvedValue(
            new Response(JSON.stringify({ people: [LUIS] }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            })
        );
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('does not search with fewer than two characters', async () => {
        const wrapper = mountPicker();

        await wrapper.get('[data-testid="people-search"]').setValue('L');
        await vi.advanceTimersByTimeAsync(PEOPLE_SEARCH_DELAY_MS * 2);

        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.get('[data-testid="people-status"]').text()).toBe(
            'Escribe al menos 2 letras.'
        );
        wrapper.unmount();
    });

    it('searches once after a pause, leaving out the people of the conversation', async () => {
        const wrapper = mountPicker({ conversationId: 'c1' });
        const input = wrapper.get('[data-testid="people-search"]');

        await input.setValue('Lu');
        await input.setValue('Lui');
        await vi.advanceTimersByTimeAsync(PEOPLE_SEARCH_DELAY_MS);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/mensajes/personas?q=Lui&conversacion=c1');
        expect(wrapper.findAll('[data-testid="people-option"]')).toHaveLength(1);
        wrapper.unmount();
    });

    it('chooses a person with the keyboard and shows them as a chip', async () => {
        const wrapper = mountPicker();
        const input = wrapper.get('[data-testid="people-search"]');

        await input.trigger('focus');
        await input.setValue('Luis');
        await vi.advanceTimersByTimeAsync(PEOPLE_SEARCH_DELAY_MS);
        await flushPromises();
        await input.trigger('keydown', { key: 'ArrowDown' });
        expect(input.attributes('aria-activedescendant')).toBeDefined();
        await input.trigger('keydown', { key: 'Enter' });

        const emitted = wrapper.emitted('update:modelValue');
        expect(emitted?.[0]?.[0]).toEqual([LUIS]);
        wrapper.unmount();
    });
});
