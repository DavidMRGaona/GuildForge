import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import Register from '../Register.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { RegistrationField } from '@/types/models';

type FakeForm = Record<string, unknown> & {
    errors: Record<string, string>;
    processing: boolean;
    post: ReturnType<typeof vi.fn>;
    reset: ReturnType<typeof vi.fn>;
};

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
const forms = vi.hoisted(() => ({ last: null as FakeForm | null }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive: makeReactive } = await import('vue');

    return {
        Link: { template: '<a><slot /></a>' },
        router: { visit: vi.fn() },
        setLayoutProps: vi.fn(),
        usePage: (): typeof page => page,
        useForm: <T extends object>(data: T): T & FakeForm => {
            const form = makeReactive({
                ...data,
                errors: {},
                processing: false,
                post: vi.fn(),
                reset: vi.fn(),
            }) as T & FakeForm;
            forms.last = form;

            return form;
        },
    };
});

const NEWSLETTER: RegistrationField = {
    key: 'newsletter.subscribe',
    label: 'Quiero recibir el boletín',
    description: 'Puedes darte de baja cuando quieras.',
    type: 'checkbox',
};

function mountLegal(props: Record<string, unknown>, locale: 'es' | 'en' = 'es'): VueWrapper {
    const i18n = createI18n({ legacy: false, locale, messages: { es, en } });

    return mount(Register, { props, global: { plugins: [i18n] } });
}

function mountPage(registrationFields?: RegistrationField[]): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(Register, {
        props: registrationFields === undefined ? {} : { registrationFields },
        global: { plugins: [i18n] },
    });
}

function form(): FakeForm {
    if (forms.last === null) {
        throw new Error('The page built no form');
    }

    return forms.last;
}

describe('Register page', () => {
    beforeEach(() => {
        forms.last = null;
        page.props = {
            authSettings: {
                registrationEnabled: true,
                loginEnabled: true,
                emailVerificationRequired: false,
            },
        };
    });

    it('asks for a public name, required, explained and starting empty', () => {
        const wrapper = mountPage();
        const input = wrapper.get('#display_name');

        expect(input.attributes('required')).toBeDefined();
        expect(form().display_name).toBe('');
        expect(wrapper.get('label[for="display_name"]').text()).toBe('Nombre público');
        expect(wrapper.get('#display_name-help').text()).toBe(
            'Es como te verán las demás personas en la web. Puede ser tu nombre o un alias.'
        );
        expect(input.attributes('aria-describedby')).toBe('display_name-help');
    });

    it('says the account name is not shown publicly', () => {
        const wrapper = mountPage();

        expect(wrapper.get('#name-help').text()).toBe('No se muestra públicamente.');
        expect(wrapper.get('#name').attributes('aria-describedby')).toBe('name-help');
    });

    it('shows the error of the public name', async () => {
        const wrapper = mountPage();
        form().errors = { display_name: 'El campo nombre público es obligatorio.' };
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain('El campo nombre público es obligatorio.');
    });

    it('draws no module fields when none are offered', () => {
        const wrapper = mountPage();

        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(0);
        expect(form().registration_fields).toEqual({});
    });

    it('draws each module field unticked, with its label tied to the checkbox', () => {
        const wrapper = mountPage([NEWSLETTER]);

        const checkbox = wrapper.find('input[type="checkbox"]');
        expect(checkbox.exists()).toBe(true);
        expect((checkbox.element as HTMLInputElement).checked).toBe(false);
        expect(form().registration_fields).toEqual({ 'newsletter.subscribe': false });

        const id = checkbox.attributes('id');
        expect(id).toBe('registration-field-newsletter--subscribe');
        const label = wrapper.find(`label[for="${id}"]`);
        expect(label.text()).toContain('Quiero recibir el boletín');
    });

    it('describes the checkbox with the module text, as plain text', () => {
        const wrapper = mountPage([{ ...NEWSLETTER, description: 'Sin <b>spam</b>' }]);

        const checkbox = wrapper.find('input[type="checkbox"]');
        const description = wrapper.find('#registration-field-newsletter--subscribe-description');
        expect(description.text()).toBe('Sin <b>spam</b>');
        expect(wrapper.find('b').exists()).toBe(false);
        expect(checkbox.attributes('aria-describedby')).toBe(
            'registration-field-newsletter--subscribe-description'
        );
    });

    it('keeps the value the person ticks in the form', async () => {
        const wrapper = mountPage([NEWSLETTER]);

        await wrapper.find('input[type="checkbox"]').trigger('change');

        expect(form().registration_fields).toEqual({ 'newsletter.subscribe': true });
    });

    it('shows the error of a module field and marks the checkbox invalid', async () => {
        const wrapper = mountPage([{ ...NEWSLETTER, description: null }]);

        form().errors['registration_fields.newsletter.subscribe'] = 'Debes aceptar el boletín.';
        await wrapper.vm.$nextTick();

        const checkbox = wrapper.find('input[type="checkbox"]');
        expect(wrapper.find('#registration-field-newsletter--subscribe-error').text()).toBe(
            'Debes aceptar el boletín.'
        );
        expect(checkbox.attributes('aria-invalid')).toBe('true');
        expect(checkbox.attributes('aria-describedby')).toBe(
            'registration-field-newsletter--subscribe-error'
        );
    });

    it('gives keys that only differ in where the dot is ids of their own', () => {
        const wrapper = mountPage([
            { ...NEWSLETTER, key: 'event.registrations-x' },
            { ...NEWSLETTER, key: 'event-registrations.x' },
        ]);

        const ids = wrapper
            .findAll('input[type="checkbox"]')
            .map((input) => input.attributes('id'));
        expect(ids).toEqual([
            'registration-field-event--registrations-x',
            'registration-field-event-registrations--x',
        ]);
    });

    it('asks to accept the terms, unticked, with a link that keeps the form open', async () => {
        const wrapper = mountLegal({ termsAsked: true });
        const box = wrapper.get('#accept_terms');

        expect((box.element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.get('label[for="accept_terms"]').text()).toContain(
            'Acepto los términos y condiciones'
        );
        expect(wrapper.get('a[href="/terminos-y-condiciones"]').attributes('target')).toBe(
            '_blank'
        );

        await box.trigger('change');
        expect(form().accept_terms).toBe(true);
        expect(box.attributes('required')).toBeDefined();

        form().errors.accept_terms = 'Falta aceptar los términos.';
        await wrapper.vm.$nextTick();
        expect(box.attributes('aria-describedby')).toBe('accept_terms-error');
        expect(wrapper.get('#accept_terms-error').text()).toBe('Falta aceptar los términos.');
    });

    it('asks for no terms while they are not published', () => {
        expect(mountLegal({}).find('#accept_terms').exists()).toBe(false);
    });

    it('leaves the module fields optional next to the terms', () => {
        const wrapper = mountLegal({ termsAsked: true, registrationFields: [NEWSLETTER] });

        expect(
            wrapper.get('#registration-field-newsletter--subscribe').attributes('required')
        ).toBeUndefined();
    });

    it('keeps the full stop of a name and never writes two', () => {
        const privacyNotice = { controller: 'Ejemplo, S.L.', email: null, policyPublished: false };

        const spanish = mountLegal({ privacyNotice }).get('#privacy-notice').text();
        expect(spanish).toContain('es Ejemplo, S.L. Los usamos');

        const english = mountLegal({ privacyNotice }, 'en').get('#privacy-notice').text();
        expect(english).toContain('Ejemplo, S.L. is responsible for your data.');
    });

    it('tells who keeps the data, with no box, and links the policy only when published', () => {
        const notice = { controller: 'Asociación Dados', email: 'datos@example.com' };
        const linked = mountLegal({ privacyNotice: { ...notice, policyPublished: true } });

        expect(linked.findAll('input[type="checkbox"]')).toHaveLength(0);
        expect(linked.get('#privacy-notice').text()).toContain(
            'El responsable de tus datos es Asociación Dados.'
        );
        expect(linked.find('a[href="/politica-de-privacidad"]').exists()).toBe(true);

        const unlinked = mountLegal({ privacyNotice: { ...notice, policyPublished: false } });
        expect(unlinked.find('a[href="/politica-de-privacidad"]').exists()).toBe(false);
        expect(unlinked.get('#privacy-notice').text()).toContain('escribe a datos@example.com');
    });

    it('draws fields in the order they come', () => {
        const wrapper = mountPage([
            NEWSLETTER,
            {
                key: 'other-module.updates',
                label: 'Novedades',
                description: null,
                type: 'checkbox',
            },
        ]);

        expect(
            wrapper.findAll('input[type="checkbox"]').map((input) => input.attributes('id'))
        ).toEqual([
            'registration-field-newsletter--subscribe',
            'registration-field-other-module--updates',
        ]);
        expect(form().registration_fields).toEqual({
            'newsletter.subscribe': false,
            'other-module.updates': false,
        });
    });
});
