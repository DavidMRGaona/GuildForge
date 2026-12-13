import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import ProfileMessagesTab from '../ProfileMessagesTab.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { MessagingSettingsProps } from '@/types/messaging';

interface VisitOptions {
    preserveScroll?: boolean;
    preserveState?: boolean;
    onStart?: () => void;
    onSuccess?: () => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
}

const router = vi.hoisted(() => ({ put: vi.fn(), delete: vi.fn() }));
const page = vi.hoisted(() => ({
    url: '/perfil?tab=mensajes',
    props: { auth: { user: null } } as Record<string, unknown>,
}));
const notifications = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ router, usePage: (): typeof page => page }));
vi.mock('@/composables/useNotifications', () => ({
    useNotifications: (): typeof notifications => notifications,
}));

const SETTINGS: MessagingSettingsProps = {
    whoCanWrite: 'anyone',
    siteOpenTo: 'public_names',
    blocked: [
        { name: 'Ana', avatarUrl: null, key: 'k-ana' },
        { name: 'Bruno', avatarUrl: 'https://res.cloudinary.com/x/bruno.jpg', key: 'k-bruno' },
    ],
};

function mountTab(settings: Partial<MessagingSettingsProps> = {}): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(ProfileMessagesTab, {
        props: { settings: { ...SETTINGS, ...settings } },
        global: { plugins: [i18n] },
    });
}

function lastCall(mock: ReturnType<typeof vi.fn>): unknown[] {
    const call = mock.mock.lastCall;
    if (call === undefined) {
        throw new Error('The router was not called');
    }

    return call;
}

describe('ProfileMessagesTab', () => {
    beforeEach(() => {
        router.put.mockReset();
        router.delete.mockReset();
        notifications.success.mockReset();
        notifications.error.mockReset();
    });

    it('offers the three choices with the saved one ticked', () => {
        const radios = mountTab({ whoCanWrite: 'nobody' }).findAll('input[type="radio"]');

        expect(radios.map((radio) => radio.attributes('value'))).toEqual([
            'anyone',
            'association_members',
            'nobody',
        ]);
        expect((radios[2]?.element as HTMLInputElement).checked).toBe(true);
    });

    it('says the site only has activity conversations when it keeps free ones off', () => {
        const wrapper = mountTab({ siteOpenTo: 'off' });

        expect(wrapper.find('[data-testid="messaging-site-off"]').text()).toContain(
            'En este sitio solo hay conversaciones de las actividades'
        );
    });

    it('leaves the note out when the site opens conversations', () => {
        expect(mountTab().find('[data-testid="messaging-site-off"]').exists()).toBe(false);
    });

    it('saves the new choice and tells the person', async () => {
        const wrapper = mountTab();
        const save = wrapper.find('[data-testid="messaging-who-save"]');
        expect(save.attributes('disabled')).toBeDefined();

        await wrapper.find('input[value="association_members"]').setValue(true);
        await wrapper.find('form').trigger('submit');

        const [url, data, options] = lastCall(router.put) as [string, unknown, VisitOptions];
        expect(url).toBe('/mensajes/preferencia');
        expect(data).toEqual({ whoCanWrite: 'association_members' });
        expect(options.preserveScroll).toBe(true);

        options.onSuccess?.();
        expect(notifications.success).toHaveBeenCalledWith('Preferencia guardada');
    });

    it('shows the server error of the choice', async () => {
        const wrapper = mountTab();
        await wrapper.find('input[value="nobody"]').setValue(true);
        await wrapper.find('form').trigger('submit');

        const [, , options] = lastCall(router.put) as [string, unknown, VisitOptions];
        options.onError?.({ whoCanWrite: 'Elige una opción válida.' });
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[role="alert"]').text()).toBe('Elige una opción válida.');
    });

    it('lists the people blocked and unblocks one by its key', async () => {
        const wrapper = mountTab();
        const row = wrapper.find('[data-blocked="k-bruno"]');
        expect(row.text()).toContain('Bruno');

        const button = row.find('button');
        expect(button.attributes('aria-label')).toBe('Desbloquear a Bruno');
        await button.trigger('click');

        const [url, options] = lastCall(router.delete) as [string, VisitOptions];
        expect(url).toBe('/mensajes/bloqueos/k-bruno');
        expect(options.preserveScroll).toBe(true);

        options.onSuccess?.();
        expect(notifications.success).toHaveBeenCalledWith('Has desbloqueado a Bruno');
    });

    it('says nobody is blocked when the list is empty', () => {
        const wrapper = mountTab({ blocked: [] });

        expect(wrapper.find('[data-testid="messaging-blocked-empty"]').text()).toBe(
            'No has bloqueado a nadie'
        );
        expect(wrapper.find('[data-testid="messaging-blocked"] ul').exists()).toBe(false);
    });
});
