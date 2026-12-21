import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { nextTick, reactive } from 'vue';
import VerificationBanner from '../VerificationBanner.vue';
import es from '@/locales/es';
import en from '@/locales/en';

interface PostOptions {
    only?: string[];
    onSuccess?: () => void;
    onHttpException?: (response: { status: number }) => boolean | void;
}

const page = reactive<{ component: string; url: string; props: Record<string, unknown> }>({
    component: 'Home',
    url: '/',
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
    router: { reload: (...args: unknown[]): unknown => reload(...args) },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

function signIn(user: Record<string, unknown>): void {
    page.props = {
        auth: {
            user: {
                id: 'u1',
                name: 'Ana',
                email: 'ana@example.com',
                verificationEmail: 'ana@example.com',
                emailVerified: false,
                mustVerifyEmail: false,
                verificationLinkAvailableIn: 0,
                ...user,
            },
        },
    };
}

function mountBanner(): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(VerificationBanner, { global: { plugins: [i18n] } });
}

describe('VerificationBanner', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        post.mockReset();
        reload.mockReset();
        form.processing = false;
        page.component = 'Home';
        page.url = '/';
        page.props = { auth: { user: null } };
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('renders nothing for guests and verified accounts', () => {
        expect(mountBanner().find('[role="region"]').exists()).toBe(false);

        signIn({ emailVerified: true, verificationLinkAvailableIn: null });

        expect(mountBanner().find('[role="region"]').exists()).toBe(false);
    });

    it('tells an account that must verify that it needs to before using everything', () => {
        signIn({ mustVerifyEmail: true });

        const text = mountBanner().text();

        expect(text).toContain('Verifica tu email para poder usar todas las funciones');
        expect(text).toContain('ana@example.com');
    });

    it('warns any other unverified account that some features may not be available', () => {
        signIn({ mustVerifyEmail: false });

        expect(mountBanner().text()).toContain(
            'Puede que algunas funciones no estén disponibles hasta que verifiques tu email'
        );
    });

    it('stays out of the notice page, which explains the same', () => {
        signIn({});
        page.component = 'Auth/VerifyEmail';

        expect(mountBanner().find('[role="region"]').exists()).toBe(false);
    });

    it('keeps the button disabled with a countdown while the server says to wait', async () => {
        signIn({ verificationLinkAvailableIn: 45 });

        const wrapper = mountBanner();
        const button = wrapper.get('[data-testid="verification-resend"]');

        expect(button.attributes('disabled')).toBeDefined();
        expect(button.text()).toBe('Reenviar en 45 s');

        await button.trigger('click');
        expect(post).not.toHaveBeenCalled();

        vi.advanceTimersByTime(45_000);
        await nextTick();

        expect(button.attributes('disabled')).toBeUndefined();
        expect(button.text()).toBe('Reenviar enlace');
    });

    it('reads long waits in minutes and hours', () => {
        signIn({ verificationLinkAvailableIn: 3_000 });
        expect(mountBanner().get('[data-testid="verification-resend"]').text()).toBe(
            'Reenviar en 50 min'
        );

        signIn({ verificationLinkAvailableIn: 7_500 });
        expect(mountBanner().get('[data-testid="verification-resend"]').text()).toBe(
            'Reenviar en 2 h 5 min'
        );
    });

    it('asks for a link reloading only auth, so the new wait comes from the server', async () => {
        signIn({});
        const wrapper = mountBanner();

        await wrapper.get('[data-testid="verification-resend"]').trigger('click');

        expect(post).toHaveBeenCalledTimes(1);
        const [url, options] = firstPost();
        expect(url).toBe('/verificar-email/reenviar');
        expect(options.only).toEqual(['auth']);

        options.onSuccess?.();
        signIn({ verificationLinkAvailableIn: 60 });
        await nextTick();

        expect(wrapper.text()).toContain('Te hemos enviado un nuevo enlace');
        expect(wrapper.get('[data-testid="verification-resend"]').text()).toBe('Reenviar en 1 min');
    });

    it('after a refusal says so and asks the server how long to wait', async () => {
        signIn({});
        const wrapper = mountBanner();

        await wrapper.get('[data-testid="verification-resend"]').trigger('click');
        const handled = firstPost()[1].onHttpException?.({ status: 429 });
        await nextTick();

        expect(handled).toBe(false);
        expect(reload).toHaveBeenCalledWith({ only: ['auth'] });
        expect(wrapper.text()).toContain('Ya has pedido un enlace hace poco');
    });

    it('shows an error for any other failure', async () => {
        signIn({});
        const wrapper = mountBanner();

        await wrapper.get('[data-testid="verification-resend"]').trigger('click');
        firstPost()[1].onHttpException?.({ status: 503 });
        await nextTick();

        expect(reload).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('No se pudo enviar el enlace');
    });
});
