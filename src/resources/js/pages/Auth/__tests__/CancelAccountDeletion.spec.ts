import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import CancelAccountDeletion from '../CancelAccountDeletion.vue';
import en from '@/locales/en';
import es from '@/locales/es';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
const post = vi.hoisted(() => vi.fn());
const setLayoutProps = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { post },
    usePage: (): typeof page => page,
    setLayoutProps,
}));

function mountPage(props: {
    cancelled: boolean;
    dueAt: string | null;
    actionUrl: string | null;
}): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(CancelAccountDeletion, { props, global: { plugins: [i18n] } });
}

const URL = '/cuenta/baja/abc?expires=1&signature=x';

describe('CancelAccountDeletion', () => {
    beforeEach(() => {
        page.props = { auth: { user: null } };
        post.mockReset();
        setLayoutProps.mockReset();
    });

    it('asks before doing anything and posts to the signed address', async () => {
        const wrapper = mountPage({
            cancelled: false,
            dueAt: '2027-01-05T10:00:00+01:00',
            actionUrl: URL,
        });

        expect(post).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('5 de enero de 2027');
        expect(wrapper.text()).toContain('tendrás que volver a apuntarte');
        expect(wrapper.text()).not.toContain('como estaba');

        await wrapper.get('button').trigger('click');

        expect(post.mock.calls[0]?.[0]).toBe(URL);
    });

    it('says the account is back and leads to signing in', () => {
        const wrapper = mountPage({ cancelled: true, dueAt: null, actionUrl: null });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.get('[role="status"]').text()).toContain('Has cancelado la baja');
        expect(wrapper.get('a').attributes('href')).toBe('/iniciar-sesion');
        expect(setLayoutProps).toHaveBeenLastCalledWith(
            expect.objectContaining({ title: 'Tu cuenta vuelve a estar activa' })
        );
    });

    it('says why it does nothing while impersonating, instead of offering the button', () => {
        page.props = { auth: { user: { id: '1' } }, impersonation: { mode: 'simulate' } };
        const wrapper = mountPage({
            cancelled: false,
            dueAt: '2027-01-05T10:00:00+01:00',
            actionUrl: URL,
        });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).toContain('mientras ves la web como otra persona');
    });

    it('says a link that no longer works does not, and offers no button', () => {
        page.props = { auth: { user: { id: '1' } } };
        const wrapper = mountPage({ cancelled: false, dueAt: null, actionUrl: null });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(wrapper.text()).toContain('ha terminado el plazo');
        expect(wrapper.get('a').attributes('href')).toBe('/');
    });
});
