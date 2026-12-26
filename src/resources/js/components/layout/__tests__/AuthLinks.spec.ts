import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { reactive } from 'vue';
import AuthLinks from '../AuthLinks.vue';
import en from '@/locales/en';
import es from '@/locales/es';

const page = reactive({
    props: { authSettings: { loginEnabled: true, registrationEnabled: true } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    router: {},
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

function links(
    loginEnabled: boolean,
    registrationEnabled: boolean,
    mobile = false
): (string | undefined)[][] {
    page.props.authSettings = { loginEnabled, registrationEnabled };
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(AuthLinks, { props: { mobile }, global: { plugins: [i18n] } })
        .findAll('a')
        .map((link) => [link.text(), link.attributes('href')]);
}

describe('AuthLinks', () => {
    beforeEach(() => {
        page.props.authSettings = { loginEnabled: true, registrationEnabled: true };
    });

    it('shows a single access button in the header bar', () => {
        expect(links(true, true)).toEqual([['Acceder', '/iniciar-sesion']]);
    });

    it('shows the access button when registration is closed', () => {
        expect(links(true, false)).toEqual([['Acceder', '/iniciar-sesion']]);
    });

    it('offers to create an account when signing in is off', () => {
        expect(links(false, true)).toEqual([['Crear cuenta', '/registro']]);
    });

    it('shows nothing when both are off', () => {
        expect(links(false, false)).toEqual([]);
    });

    it('keeps both entries in the mobile menu', () => {
        expect(links(true, true, true)).toEqual([
            ['Iniciar sesión', '/iniciar-sesion'],
            ['Crear cuenta', '/registro'],
        ]);
    });
});
