import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { nextTick, reactive } from 'vue';
import VerifyEmail from '../VerifyEmail.vue';
import es from '@/locales/es';
import en from '@/locales/en';

interface PostOptions {
    only?: string[];
    onSuccess?: () => void;
    onHttpException?: (response: { status: number }) => boolean | void;
}

const page = reactive<{ component: string; url: string; props: Record<string, unknown> }>({
    component: 'Auth/VerifyEmail',
    url: '/verificar-email',
    props: {},
});
const post = vi.fn<(url: string, options: PostOptions) => void>();
const form = reactive({ processing: false, post });
const reload = vi.fn();

function firstPost(): [string, PostOptions] {
    const call = post.mock.calls[0];

    if (call === undefined) {
        throw new Error('Nothing was posted');
    }

    return call;
}

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    useForm: (): typeof form => form,
    setLayoutProps: (): void => undefined,
    router: { reload: (...args: unknown[]): unknown => reload(...args), post: vi.fn() },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

function mountPage(availableIn: number | null): VueWrapper {
    page.props = {
        auth: {
            user: {
                id: 'u1',
                email: 'ana@example.com',
                emailVerified: false,
                verificationLinkAvailableIn: availableIn,
            },
        },
    };
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(VerifyEmail, {
        props: { email: 'ana@example.com', pendingEmail: null },
        global: { plugins: [i18n] },
    });
}

describe('VerifyEmail', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        post.mockReset();
        reload.mockReset();
        form.processing = false;
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('keeps the resend disabled with a countdown while the server says to wait', async () => {
        const wrapper = mountPage(30);
        const button = wrapper.get('[data-testid="verification-resend"]');

        expect(button.attributes('disabled')).toBeDefined();
        expect(button.text()).toBe('Reenviar en 30 s');

        vi.advanceTimersByTime(30_000);
        await nextTick();

        expect(button.attributes('disabled')).toBeUndefined();
        expect(button.text()).toBe('Reenviar correo de verificación');
    });

    it('handles a refusal itself instead of the generic error dialog', async () => {
        const wrapper = mountPage(0);

        await wrapper.get('[data-testid="verification-resend"]').trigger('click');
        const [url, options] = firstPost();
        const handled = options.onHttpException?.({ status: 429 });
        await nextTick();

        expect(url).toBe('/verificar-email/reenviar');
        expect(options.only).toEqual(['auth']);
        expect(handled).toBe(false);
        expect(reload).toHaveBeenCalledWith({ only: ['auth'] });
        expect(wrapper.get('[role="status"]').text()).toContain(
            'Ya has pedido un enlace hace poco'
        );
    });

    it('says the link was sent', async () => {
        const wrapper = mountPage(0);

        await wrapper.get('[data-testid="verification-resend"]').trigger('click');
        firstPost()[1].onSuccess?.();
        await nextTick();

        expect(wrapper.get('[role="status"]').text()).toContain('Te hemos enviado un nuevo enlace');
    });
});
