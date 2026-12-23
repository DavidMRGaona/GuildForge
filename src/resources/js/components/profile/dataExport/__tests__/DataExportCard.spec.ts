import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import DataExportCard from '../DataExportCard.vue';
import DataExportDialog from '../DataExportDialog.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { DataExportProps } from '@/types/dataExport';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
const reload = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Link: { template: '<a><slot /></a>' },
    router: { visit: vi.fn(), reload },
    usePage: (): typeof page => page,
}));

const NEVER: DataExportProps = {
    status: null,
    fileGone: false,
    requestedAt: null,
    availableAt: null,
    copy: null,
    missingModules: [],
    undeclaredModules: [],
};
const COPY = {
    url: 'https://example.com/perfil/mis-datos/1?signature=abc',
    readyAt: '2027-01-10T10:00:00+00:00',
    expiresAt: '2027-01-17T10:00:00+00:00',
    missingModules: [],
    undeclaredModules: [],
};

function mountCard(
    dataExport: Partial<DataExportProps> = {},
    options: { mustVerifyEmail?: boolean; asksForCode?: boolean } = {}
): ReturnType<typeof mount> {
    page.props = {
        auth: { user: { id: '1', mustVerifyEmail: options.mustVerifyEmail ?? false } },
    };
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(DataExportCard, {
        props: {
            dataExport: { ...NEVER, ...dataExport },
            asksForCode: options.asksForCode ?? false,
        },
        global: { plugins: [i18n], stubs: { DataExportDialog: true } },
        attachTo: document.body,
    });
}

describe('DataExportCard', () => {
    beforeEach(() => {
        reload.mockReset();
        document.body.innerHTML = '';
    });

    it('offers a copy to somebody who never asked for one', async () => {
        const wrapper = mountCard();

        expect(wrapper.find('[data-testid="data-export-status"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="data-export-copy"]').exists()).toBe(false);
        const button = wrapper.get('button');
        expect(button.text()).toBe('Descargar mis datos');

        await button.trigger('click');

        expect(wrapper.getComponent(DataExportDialog).props('open')).toBe(true);
    });

    it('says it is being prepared and when another one may be asked for', () => {
        const wrapper = mountCard({
            status: 'pending',
            requestedAt: '2027-01-10T10:00:00+00:00',
            availableAt: '2027-01-11T10:00:00+00:00',
        });

        expect(wrapper.get('[data-testid="data-export-status"]').text()).toContain(
            '10 de enero de 2027'
        );
        const button = wrapper.get('button');
        expect(button.attributes('disabled')).toBeDefined();
        expect(button.attributes('aria-describedby')).toBe('data-export-available-at');
        expect(wrapper.get('#data-export-available-at').text()).toContain('11 de enero de 2027');
    });

    it('links the copy as a plain file, with what it leaves out and until when', () => {
        const wrapper = mountCard({
            status: 'ready',
            availableAt: '2027-01-11T10:00:00+00:00',
            copy: { ...COPY, missingModules: ['Encuestas', 'Mesas'] },
        });

        expect(wrapper.get('[data-testid="data-export-download"]').attributes('href')).toBe(
            COPY.url
        );
        const text = wrapper.get('[data-testid="data-export-copy"]').text();
        expect(text).toContain('17 de enero de 2027');
        expect(text).toContain('que no estaban activas: Encuestas y Mesas');
    });

    it('tells apart the modules that did not say what they keep', () => {
        const wrapper = mountCard({
            status: 'ready',
            copy: { ...COPY, undeclaredModules: ['Torneos'] },
            undeclaredModules: ['Torneos'],
        });

        const text = wrapper.get('[data-testid="data-export-copy"]').text();
        expect(text).toContain('no indicaban qué datos personales guardan');
        expect(text).toContain('Torneos');
        expect(text).not.toContain('no estaban activas');
        expect(wrapper.getComponent(DataExportDialog).props('undeclaredModules')).toEqual([
            'Torneos',
        ]);
    });

    it('says plainly that a copy failed or its file is gone, and lets the person ask again', () => {
        const failed = mountCard({ status: 'failed' });
        expect(failed.get('[data-testid="data-export-status"]').text()).toContain(
            'No hemos podido preparar'
        );
        expect(failed.get('button').attributes('disabled')).toBeUndefined();

        const gone = mountCard({ status: 'ready', fileGone: true });
        expect(gone.get('[data-testid="data-export-status"]').text()).toContain(
            'ya no está en el servidor'
        );
        expect(gone.get('button').attributes('disabled')).toBeUndefined();
    });

    // The stored hash may also be renewed at sign-in, with nobody changing the password
    it('says a copy was deleted for security, without claiming the password changed', () => {
        const wrapper = mountCard({
            status: 'withdrawn',
            availableAt: '2027-01-11T10:00:00+00:00',
        });

        expect(wrapper.get('[data-testid="data-export-status"]').text()).toBe(
            'Borramos tu última copia por seguridad. Ocurre, por ejemplo, al cambiar la contraseña de tu cuenta.'
        );
        expect(wrapper.get('button').attributes('disabled')).toBeDefined();
    });

    it('is closed to an account that must verify its email', () => {
        const wrapper = mountCard({}, { mustVerifyEmail: true });

        expect(wrapper.get('button').attributes('disabled')).toBeDefined();
        expect(wrapper.find('#data-export-verification-required').exists()).toBe(true);
    });

    it('asks the page for the new state once requested and moves the focus to it', async () => {
        const wrapper = mountCard();

        wrapper.getComponent(DataExportDialog).vm.$emit('requested');
        const options = reload.mock.calls[0]?.[0] as { only: string[]; onFinish: () => void };
        expect(options.only).toEqual(['dataExport']);

        await wrapper.setProps({ dataExport: { ...NEVER, status: 'pending' } });
        options.onFinish();
        await wrapper.vm.$nextTick();

        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="data-export-status"]').element
        );
    });
});
