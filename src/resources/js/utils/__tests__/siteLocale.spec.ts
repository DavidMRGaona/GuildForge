import { afterEach, describe, expect, it } from 'vitest';
import { loadModuleTranslationsFromProps } from '@/utils/moduleTranslations';
import { createSiteI18n, resolveSiteLocale } from '@/utils/siteLocale';

function pageDeclaring(lang: string): HTMLElement {
    const root = document.createElement('html');
    root.lang = lang;

    return root;
}

describe('resolveSiteLocale', () => {
    it.each([
        ['es', 'es'],
        ['es-ES', 'es'],
        ['en', 'en'],
        ['en-GB', 'en'],
        ['en_US', 'en'],
        ['EN-gb', 'en'],
        ['fr', 'es'],
        ['ca-ES', 'es'],
        ['english', 'es'],
        ['', 'es'],
    ])('serves %j in %j', (declared, locale) => {
        expect(resolveSiteLocale(declared)).toBe(locale);
    });
});

describe('createSiteI18n', () => {
    afterEach(() => {
        document.documentElement.removeAttribute('lang');
    });

    it.each([
        ['es', 'es', 'es', 'Cancelar'],
        ['en', 'en', 'en', 'Cancel'],
        ['en-GB', 'en', 'en-GB', 'Cancel'],
        // No texts in French: the page is in Spanish and says so
        ['fr', 'es', 'es', 'Cancelar'],
        ['', 'es', 'es', 'Cancelar'],
    ])(
        'speaks the language of a page declaring %j, and the page says the same',
        (declared, locale, lang, cancel) => {
            const root = pageDeclaring(declared);

            const i18n = createSiteI18n(root);

            expect(i18n.global.locale.value).toBe(locale);
            expect(i18n.global.t('common.cancel')).toBe(cancel);
            expect(root.lang).toBe(lang);
            expect(resolveSiteLocale(root.lang)).toBe(i18n.global.locale.value);
        }
    );

    it('gives the texts of the modules in the same language', () => {
        const i18n = createSiteI18n(pageDeclaring('en-GB'));

        loadModuleTranslationsFromProps(
            i18n as Parameters<typeof loadModuleTranslationsFromProps>[0],
            {
                'site-locale-probe': {
                    es: { siteLocaleProbe: 'Mesas' },
                    en: { siteLocaleProbe: 'Tables' },
                },
            }
        );

        expect(i18n.global.t('siteLocaleProbe')).toBe('Tables');
    });
});
