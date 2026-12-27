import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import AccountDeletionDialog from '../AccountDeletionDialog.vue';
import en from '@/locales/en';
import es from '@/locales/es';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    router: { visit: vi.fn(), post: vi.fn() },
    usePage: (): typeof page => page,
}));

const fetchMock = vi.fn();
const assign = vi.fn();

const PREVIEW = {
    dueAt: '2027-01-05T10:00:00+01:00',
    retained: [
        {
            label: 'Libro de socios',
            until: '2033-01-15',
            atLeast: false,
            restErased: false,
            reason: 'Lo pide la ley',
        },
        {
            label: 'Cargos',
            until: null,
            atLeast: false,
            restErased: false,
            reason: 'La asociación lo ha decidido',
        },
        {
            label: 'Junta directiva',
            until: '2031-06-30',
            atLeast: true,
            restErased: false,
            reason: 'El cargo sigue vigente',
        },
        {
            label: 'Contactos',
            until: '2027-02-05',
            atLeast: false,
            restErased: true,
            reason: 'Un teléfono está escrito junto a otros',
        },
    ],
    inactiveModules: ['Encuestas'],
    undeclaredModules: ['Inventario'],
    uninstalledModules: ['Tablón antiguo'],
    associationMember: true,
};

function answer(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

async function openDialog(twoFactorActive = false): Promise<VueWrapper> {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });
    const wrapper = mount(AccountDeletionDialog, {
        props: { open: false, twoFactorActive },
        global: { plugins: [i18n], stubs: { Teleport: true } },
        attachTo: document.body,
    });
    await wrapper.setProps({ open: true });
    await flushPromises();

    return wrapper;
}

function lastBody(): unknown {
    const [, init] = fetchMock.mock.calls.at(-1) as [string, RequestInit];

    return JSON.parse(String(init.body));
}

describe('AccountDeletionDialog', () => {
    beforeEach(() => {
        page.props = { auth: { user: { id: 'u1' } }, webPush: null };
        fetchMock.mockReset();
        assign.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('location', { ...window.location, assign });
        HTMLDialogElement.prototype.showModal = vi.fn();
        HTMLDialogElement.prototype.close = vi.fn();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('says until when it can be undone, what the law keeps and what is left out before asking', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));

        const wrapper = await openDialog();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/perfil/baja/previa');
        expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'POST' });
        expect(wrapper.get('[data-testid="account-deletion-text"]').text()).toContain(
            '5 de enero de 2027'
        );
        const retained = wrapper.get('[data-testid="account-deletion-retained"]').text();
        expect(retained).toContain('Esto lo conservamos un tiempo');
        const kept = wrapper.findAll('[data-testid="account-deletion-retained"] li');
        expect(kept[0]?.text()).toContain('Libro de socios');
        expect(kept[0]?.text()).toContain('Lo pide la ley');
        // The day is the source's to explain: it may not be when the data goes
        expect(kept[0]?.text()).toContain('Fecha orientativa: 15 de enero de 2033');
        expect(kept[1]?.text()).toContain('Cargos');
        expect(kept[1]?.text()).toContain('Sin fecha de fin');
        // The earliest day it may go, nobody knows which yet (core#1165)
        expect(kept[2]?.text()).toContain('Al menos hasta el 30 de junio de 2031.');
        expect(kept[2]?.text()).not.toContain('Fecha orientativa');
        // Only what could not be told apart is left, and the person reads it (core#1381)
        expect(kept[3]?.text()).toContain('Solo una parte. Lo demás se borra.');
        expect(kept[0]?.text()).not.toContain('Solo una parte');
        expect(retained).not.toContain('Hasta');
        const inactive = wrapper.get('[data-testid="account-deletion-modules"]').text();
        expect(inactive).toContain('Encuestas');
        expect(inactive).not.toContain('Tablón antiguo');
        const uninstalled = wrapper
            .get('[data-testid="account-deletion-uninstalled-modules"]')
            .text();
        expect(uninstalled).toContain('Tablón antiguo');
        expect(uninstalled).toContain('vuelva a instalar');
        expect(wrapper.get('[data-testid="account-deletion-member"]').text()).toBe(
            'Esto cierra tu cuenta en la web. No es la baja como socio: para eso, escribe a la asociación.'
        );
        const undeclared = wrapper
            .get('[data-testid="account-deletion-undeclared-modules"]')
            .text();
        expect(undeclared).toContain('No podemos asegurar que se borren tus datos');
        expect(undeclared).toContain('Inventario');
        expect(wrapper.find('input[autocomplete="one-time-code"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="account-deletion-activities"]').text()).toContain(
            'tendrás que volver a apuntarte'
        );
    });

    it('says the copy of the data goes too, with the names the account page gives', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));

        const wrapper = await openDialog();

        const copy = wrapper.get('[data-testid="account-deletion-copy"]').text();
        expect(copy).toContain(`"${es.auth.profile.dataExport.request}"`);
        expect(copy).toContain('se borra la que tengas y no podrás pedir otra');
        expect(en.auth.profile.deletion.dialog.copy).toContain(
            `"${en.auth.profile.dataExport.request}"`
        );
    });

    it('leaves out what does not apply', async () => {
        fetchMock.mockResolvedValueOnce(
            answer({
                ...PREVIEW,
                retained: [],
                inactiveModules: [],
                undeclaredModules: [],
                uninstalledModules: [],
                associationMember: false,
            })
        );

        const wrapper = await openDialog();

        expect(wrapper.find('[data-testid="account-deletion-retained"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="account-deletion-member"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="account-deletion-modules"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="account-deletion-undeclared-modules"]').exists()).toBe(
            false
        );
        expect(wrapper.find('[data-testid="account-deletion-uninstalled-modules"]').exists()).toBe(
            false
        );
    });

    it('only shows why when it is refused', async () => {
        fetchMock.mockResolvedValueOnce(
            answer({ message: 'Eres la única persona', reason: 'last_administrator' }, 409)
        );

        const wrapper = await openDialog();

        expect(wrapper.get('[role="alert"]').text()).toBe('Eres la única persona');
        expect(wrapper.find('input').exists()).toBe(false);
        expect(wrapper.find('button[type="submit"]').exists()).toBe(false);
    });

    it('needs the box, sends the code with two-factor on and ends signed out', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog(true);
        const submitDisabled = (): string | undefined =>
            wrapper.get('button[type="submit"]').attributes('disabled');
        expect(submitDisabled()).toBeDefined();

        await wrapper.get('input[type="password"]').setValue('secreta');
        await wrapper.get('input[autocomplete="one-time-code"]').setValue('123456');
        await wrapper.get('input[type="checkbox"]').setValue(true);
        expect(submitDisabled()).toBeUndefined();

        fetchMock.mockResolvedValueOnce(answer({ dueAt: PREVIEW.dueAt, mailed: true }));
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(lastBody()).toEqual({
            current_password: 'secreta',
            confirmation: true,
            code: '123456',
        });
        expect(wrapper.text()).toContain('Tu cuenta está desactivada');
        expect(wrapper.text()).toContain('Te hemos enviado un correo');
        expect(wrapper.find('input').exists()).toBe(false);

        await wrapper.get('button').trigger('click');
        expect(assign).toHaveBeenCalledWith('/');
        expect(wrapper.emitted('update:open')).toBeUndefined();
    });

    it('shows each error on its field and keeps the dialog', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog();
        await wrapper.get('input[type="checkbox"]').setValue(true);
        fetchMock.mockResolvedValueOnce(
            answer({ errors: { current_password: ['La contraseña no es correcta.'] } }, 422)
        );

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const password = wrapper.get('input[type="password"]');
        expect(password.attributes('aria-invalid')).toBe('true');
        expect(wrapper.text()).toContain('La contraseña no es correcta.');
        expect(assign).not.toHaveBeenCalled();
    });

    it('says so when the mail to cancel it could not be sent', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog();
        await wrapper.get('input[type="checkbox"]').setValue(true);
        fetchMock.mockResolvedValueOnce(answer({ dueAt: PREVIEW.dueAt, mailed: false }));

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const text = wrapper.get('[data-testid="account-deletion-text"]').text();
        expect(text).toContain('escribe a la administración antes del 5 de enero de 2027');
        expect(text).not.toContain('Te hemos enviado');
    });

    it.each([
        ['the network fails', (): Promise<Response> => Promise.reject(new TypeError('offline'))],
        [
            'the server breaks',
            (): Promise<Response> => Promise.resolve(answer({ message: 'Server Error' }, 500)),
        ],
        [
            'the session is gone',
            (): Promise<Response> => Promise.resolve(answer({ message: 'Unauthenticated.' }, 401)),
        ],
    ])('asks to look at the mail before repeating it when %s', async (_case, outcome) => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog();
        await wrapper.get('input[type="checkbox"]').setValue(true);
        fetchMock.mockImplementationOnce(outcome);

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toContain(
            'Antes de repetirla, mira tu correo'
        );
    });

    it('keeps the reason the server gives when it was not done', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog();
        await wrapper.get('input[type="checkbox"]').setValue(true);
        fetchMock.mockResolvedValueOnce(
            answer(
                { message: 'No podemos tramitar la baja', reason: 'personal_data_unavailable' },
                503
            )
        );

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(wrapper.get('[role="alert"]').text()).toBe('No podemos tramitar la baja');
    });

    it('takes a wrong code to its own field and announces it', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog(true);
        await wrapper.get('input[type="checkbox"]').setValue(true);
        fetchMock.mockResolvedValueOnce(
            answer({ errors: { code: ['El código no es correcto.'] } }, 422)
        );

        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(document.activeElement).toBe(
            wrapper.get('input[autocomplete="one-time-code"]').element
        );
        expect(wrapper.get('[role="alert"]').text()).toBe('El código no es correcto.');
    });

    it('asks for the code when two-factor was turned on since the page loaded', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog();
        await wrapper.get('input[type="password"]').setValue('secreta');
        await wrapper.get('input[type="checkbox"]').setValue(true);
        fetchMock.mockResolvedValueOnce(
            answer({ message: 'x', errors: { code: ['Escribe un código.'] } }, 422)
        );
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const code = wrapper.get('input[autocomplete="one-time-code"]');
        expect(document.activeElement).toBe(code.element);
        expect(wrapper.get('[role="alert"]').text()).toBe('Escribe un código.');

        await code.setValue('123456');
        fetchMock.mockResolvedValueOnce(answer({ dueAt: PREVIEW.dueAt, mailed: true }));
        await wrapper.get('form').trigger('submit');
        await flushPromises();
        expect(lastBody()).toMatchObject({ code: '123456' });
    });

    it('keeps nothing typed once closed', async () => {
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        const wrapper = await openDialog();
        await wrapper.get('input[type="password"]').setValue('secreta');

        await wrapper.setProps({ open: false });
        fetchMock.mockResolvedValueOnce(answer(PREVIEW));
        await wrapper.setProps({ open: true });
        await flushPromises();

        expect(wrapper.get<HTMLInputElement>('input[type="password"]').element.value).toBe('');
    });

    it('ignores an answer that comes after closing', async () => {
        let resolve: (response: Response) => void = () => undefined;
        fetchMock.mockReturnValueOnce(new Promise<Response>((done) => (resolve = done)));
        const wrapper = await openDialog();
        await wrapper.setProps({ open: false });

        resolve(answer(PREVIEW));
        await flushPromises();

        expect(wrapper.find('input').exists()).toBe(false);
    });
});
