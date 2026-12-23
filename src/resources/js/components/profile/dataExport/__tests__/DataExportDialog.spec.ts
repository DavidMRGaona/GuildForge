import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import DataExportDialog from '../DataExportDialog.vue';
import en from '@/locales/en';
import es from '@/locales/es';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
const notifications = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { visit: vi.fn() },
    usePage: (): typeof page => page,
}));

vi.mock('@/composables/useNotifications', () => ({
    useNotifications: (): typeof notifications => notifications,
}));

const fetchMock = vi.fn();

function answer(status: number, body: unknown = null): Response {
    return new Response(body === null ? null : JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

async function openDialog(
    props: { asksForCode?: boolean; missingModules?: string[]; undeclaredModules?: string[] } = {}
): Promise<ReturnType<typeof mount>> {
    page.props = { auth: { user: { id: '1', mustVerifyEmail: false } } };
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });
    const wrapper = mount(DataExportDialog, {
        props: {
            open: false,
            asksForCode: false,
            missingModules: [],
            undeclaredModules: [],
            ...props,
        },
        global: { plugins: [i18n], stubs: { Teleport: true } },
    });
    await wrapper.setProps({ open: true });

    return wrapper;
}

async function submit(wrapper: ReturnType<typeof mount>): Promise<void> {
    await wrapper.get('form').trigger('submit');
    await flushPromises();
}

function sentBody(): unknown {
    const [, init] = fetchMock.mock.calls.at(-1) as [string, RequestInit];

    return JSON.parse(init.body as string);
}

describe('DataExportDialog', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        notifications.success.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        HTMLDialogElement.prototype.showModal = vi.fn();
        HTMLDialogElement.prototype.close = vi.fn();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks for the password alone without two-factor authentication', async () => {
        const wrapper = await openDialog();
        expect(wrapper.find('[name="code"]').exists()).toBe(false);

        fetchMock.mockResolvedValueOnce(answer(204));
        await wrapper.get('[name="current_password"]').setValue('secret-pass');
        await submit(wrapper);

        expect(fetchMock.mock.calls[0]?.[0]).toBe('/perfil/mis-datos');
        expect(sentBody()).toEqual({ current_password: 'secret-pass' });
        expect(wrapper.emitted('requested')).toHaveLength(1);
        expect(wrapper.emitted('update:open')?.at(-1)).toEqual([false]);
        expect(notifications.success).toHaveBeenCalledOnce();
    });

    it('asks for a code too with two-factor authentication on', async () => {
        const wrapper = await openDialog({ asksForCode: true });

        fetchMock.mockResolvedValueOnce(answer(204));
        await wrapper.get('[name="current_password"]').setValue('secret-pass');
        await wrapper.get('[name="code"]').setValue('123456');
        await submit(wrapper);

        expect(sentBody()).toEqual({ current_password: 'secret-pass', code: '123456' });
    });

    it('shows the error on its field and stays open', async () => {
        const wrapper = await openDialog();

        fetchMock.mockResolvedValueOnce(
            answer(422, { errors: { current_password: ['La contraseña no es correcta.'] } })
        );
        await submit(wrapper);

        expect(wrapper.text()).toContain('La contraseña no es correcta.');
        expect(wrapper.get('[name="current_password"]').attributes('aria-invalid')).toBe('true');
        expect(wrapper.emitted('requested')).toBeUndefined();
    });

    it('asks for the code when it was turned on in another tab meanwhile', async () => {
        const wrapper = await openDialog();

        fetchMock.mockResolvedValueOnce(answer(422, { errors: { code: ['Falta el código.'] } }));
        await submit(wrapper);

        expect(wrapper.find('[name="code"]').exists()).toBe(true);
    });

    it('says why the server refused', async () => {
        const wrapper = await openDialog();

        fetchMock.mockResolvedValueOnce(
            answer(409, { reason: 'too_soon', message: 'Ya has pedido una copia.' })
        );
        await submit(wrapper);

        expect(wrapper.get('[role="alert"]').text()).toBe('Ya has pedido una copia.');
    });

    it('tells before asking which modules the copy leaves out', async () => {
        const wrapper = await openDialog({ missingModules: ['Encuestas'] });

        expect(wrapper.get('[data-testid="data-export-missing"]').text()).toContain(
            'que no están activas: Encuestas'
        );
    });

    it('tells before asking which modules did not say what they keep', async () => {
        const wrapper = await openDialog({ undeclaredModules: ['Torneos'] });

        expect(wrapper.find('[data-testid="data-export-missing"]').exists()).toBe(false);
        const text = wrapper.get('[data-testid="data-export-undeclared"]').text();
        expect(text).toContain('no indican qué datos personales guardan');
        expect(text).toContain('Torneos');
    });

    it('forgets what was typed once closed', async () => {
        const wrapper = await openDialog();
        await wrapper.get('[name="current_password"]').setValue('secret-pass');

        await wrapper.setProps({ open: false });
        await wrapper.setProps({ open: true });

        expect((wrapper.get('[name="current_password"]').element as HTMLInputElement).value).toBe(
            ''
        );
    });
});
