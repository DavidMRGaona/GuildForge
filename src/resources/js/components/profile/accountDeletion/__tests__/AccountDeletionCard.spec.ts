import { describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import AccountDeletionCard from '../AccountDeletionCard.vue';
import en from '@/locales/en';
import es from '@/locales/es';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: { visit: vi.fn() },
    usePage: (): typeof page => page,
}));

function mountCard(props: Record<string, unknown>): VueWrapper {
    page.props = props;
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(AccountDeletionCard, {
        props: { twoFactorActive: false },
        global: { plugins: [i18n], stubs: { AccountDeletionDialog: true, HelpLink: true } },
    });
}

describe('AccountDeletionCard', () => {
    it('opens the dialog', async () => {
        const wrapper = mountCard({ auth: { user: { id: '1' } }, impersonation: null });

        await wrapper.get('button').trigger('click');

        expect(wrapper.getComponent({ name: 'AccountDeletionDialog' }).attributes('open')).toBe(
            'true'
        );
    });

    it('is out of reach while impersonating, and says why', () => {
        const wrapper = mountCard({
            auth: { user: { id: '1' } },
            impersonation: { mode: 'simulate' },
        });

        const button = wrapper.get<HTMLButtonElement>('button');
        expect(button.element.disabled).toBe(true);
        expect(wrapper.get(`#${button.attributes('aria-describedby')}`).text()).toContain(
            'mientras ves la web como otra persona'
        );
    });

    it('is out of reach until the email is verified', () => {
        const wrapper = mountCard({ auth: { user: { id: '1', mustVerifyEmail: true } } });

        expect(wrapper.get<HTMLButtonElement>('button').element.disabled).toBe(true);
    });
});
