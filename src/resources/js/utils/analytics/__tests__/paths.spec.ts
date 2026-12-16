import { describe, expect, it } from 'vitest';
import { analyticsPath, analyticsReferrer, matchesPattern } from '../paths';

const ORIGIN = 'https://example.test';
const RULES = {
    excludedPaths: ['/perfil', '/perfil/*', '/mensajes/*', '/restablecer-contrasena/*'],
    groupedPaths: ['/miembros/*'],
};

describe('matchesPattern', () => {
    it('matches an exact path with or without a trailing slash', () => {
        expect(matchesPattern('/perfil', '/perfil')).toBe(true);
        expect(matchesPattern('/perfil', '/perfil/')).toBe(true);
        expect(matchesPattern('/perfil', '/perfiles')).toBe(false);
    });

    it('matches what is below a prefix but not the prefix itself', () => {
        expect(matchesPattern('/mensajes/*', '/mensajes/abc')).toBe(true);
        expect(matchesPattern('/mensajes/*', '/mensajes')).toBe(false);
        expect(matchesPattern('/mensajes/*', '/mensajesx/abc')).toBe(false);
    });
});

describe('analyticsPath', () => {
    it('keeps the path and drops the query and the fragment', () => {
        expect(
            analyticsPath('https://example.test/eventos?email=a@b.c&page=2#top', ORIGIN, RULES)
        ).toBe('/eventos');
        expect(analyticsPath('/eventos/', ORIGIN, RULES)).toBe('/eventos');
        expect(analyticsPath('/', ORIGIN, RULES)).toBe('/');
    });

    it('sends nothing for an excluded path', () => {
        expect(analyticsPath('/perfil?tab=seguridad', ORIGIN, RULES)).toBeNull();
        expect(
            analyticsPath('/mensajes/0190a8d2-7c1e-7cc4-9f3e-0123456789ab', ORIGIN, RULES)
        ).toBeNull();
        expect(analyticsPath('/restablecer-contrasena/abc', ORIGIN, RULES)).toBeNull();
    });

    it('sends a public profile as its group, never its address', () => {
        expect(analyticsPath('/miembros/ana-garcia', ORIGIN, RULES)).toBe('/miembros/*');
        expect(analyticsPath('/miembros/ana-garcia/tarjeta', ORIGIN, RULES)).toBe('/miembros/*');
    });

    it('writes ids and tokens of any path as a star', () => {
        expect(
            analyticsPath(
                '/correos/baja/0190a8d2-7c1e-7cc4-9f3e-0123456789ab/core.account',
                ORIGIN,
                RULES
            )
        ).toBe('/correos/baja/*/core.account');
        expect(analyticsPath(`/descargas/${'a1'.repeat(20)}`, ORIGIN, RULES)).toBe('/descargas/*');
        // Digits alone too, as the server writes them
        expect(analyticsPath('/foro/hilos/1234/pagina/2', ORIGIN, RULES)).toBe(
            '/foro/hilos/*/pagina/*'
        );
        expect(
            analyticsPath(
                '/calendario/personal/Ab3dEf-hIjKlMnOpQrStUvWxYz012345678_abcdefg.ics',
                ORIGIN,
                RULES
            )
        ).toBe('/calendario/personal/*');
        expect(
            analyticsPath('/eventos/campeonato-de-warhammer-40k-de-primavera', ORIGIN, RULES)
        ).toBe('/eventos/campeonato-de-warhammer-40k-de-primavera');
    });

    it('checks the decoded path, so an encoded one is no way around the list', () => {
        expect(analyticsPath('/%70erfil', ORIGIN, RULES)).toBeNull();
    });

    it('sends nothing for another site', () => {
        expect(analyticsPath('https://other.example/eventos', ORIGIN, RULES)).toBeNull();
    });
});

describe('analyticsReferrer', () => {
    it('writes a page of this site as its path', () => {
        expect(analyticsReferrer('https://example.test/eventos?page=3', ORIGIN, RULES)).toBe(
            '/eventos'
        );
        expect(analyticsReferrer('/miembros/ana', ORIGIN, RULES)).toBe('/miembros/*');
    });

    it('says nothing about an excluded page', () => {
        expect(analyticsReferrer('https://example.test/mensajes/abc', ORIGIN, RULES)).toBe('');
    });

    it('keeps only the origin of another site', () => {
        expect(analyticsReferrer('https://forum.example/u/ana?x=1#y', ORIGIN, RULES)).toBe(
            'https://forum.example/'
        );
        expect(analyticsReferrer('android-app://com.example', ORIGIN, RULES)).toBe('');
        expect(analyticsReferrer('', ORIGIN, RULES)).toBe('');
    });
});
