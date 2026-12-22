import { afterEach, describe, expect, it } from 'vitest';
import { parseDateField } from '@/utils/dateTimeFields';
import { loadModuleTranslationsFromProps } from '@/utils/moduleTranslations';
import { createSiteI18n, resolveSiteLanguage, resolveSiteLocale } from '@/utils/siteLocale';

function pageDeclaring(lang: string): HTMLElement {
    const root = document.createElement('html');
    root.lang = lang;

    return root;
}

describe('resolveSiteLocale', () => {
    it.each([
        ['es', 'es', 'es'],
        ['es-ES', 'es-ES', 'es'],
        ['en', 'en', 'en'],
        ['en-GB', 'en-GB', 'en'],
        ['en_US', 'en-US', 'en'],
        ['EN-gb', 'en-GB', 'en'],
        // Not a tag Intl can format with: the language alone
        ['en-!!', 'en', 'en'],
        ['fr', 'es', 'es'],
        ['ca-ES', 'es', 'es'],
        ['english', 'es', 'es'],
        ['', 'es', 'es'],
    ])('serves %j as %j, in %j', (declared, locale, language) => {
        expect(resolveSiteLocale(declared)).toBe(locale);
        expect(resolveSiteLanguage(declared)).toBe(language);
    });
});

describe('createSiteI18n', () => {
    afterEach(() => {
        document.documentElement.removeAttribute('lang');
    });

    it.each([
        ['es', 'es', 'es', 'Cancelar'],
        ['en', 'en', 'en', 'Cancel'],
        ['en-GB', 'en-GB', 'en-GB', 'Cancel'],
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

    it.each([
        ['es', 'en', 'Only in English'],
        ['en', 'es', 'Solo en castellano'],
        ['en-GB', 'es', 'Solo en castellano'],
    ])(
        'shows a page in %j a text it lacks in %j, never the raw key',
        (declared, language, text) => {
            const i18n = createSiteI18n(pageDeclaring(declared));
            i18n.global.setLocaleMessage(language, {
                ...i18n.global.getLocaleMessage(language),
                siteLocaleOnly: text,
            });

            expect(i18n.global.t('siteLocaleOnly')).toBe(text);
        }
    );

    it.each([
        // Month first, and the week starts on Sunday, for English without a region
        ['en', '08/01/2027', '2027-08-01'],
        ['en-GB', '08/01/2027', '2027-01-08'],
        ['es', '08/01/2027', '2027-01-08'],
    ])('keeps the region of %j to read a typed date', (declared, typed, day) => {
        const i18n = createSiteI18n(pageDeclaring(declared));

        expect(parseDateField(typed, i18n.global.locale.value)).toBe(day);
    });
});
