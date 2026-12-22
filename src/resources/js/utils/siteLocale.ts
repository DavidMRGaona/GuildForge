/**
 * The site's language (core#1101). The server is the one that decides it, from the application's locale,
 * and declares it in <html lang>; the browser follows. Module translations are merged per language into
 * the same instance, so they follow too.
 */
import { createI18n, type I18n } from 'vue-i18n';

import en from '@/locales/en';
import es from '@/locales/es';

const messages = { es, en };

export type SiteLocale = keyof typeof messages;

/** A composition API instance (`locale` is a ref); its messages are not typed key by key */
type SiteI18n = I18n<
    Record<string, never>,
    Record<string, never>,
    Record<string, never>,
    string,
    false
>;

/** Shown when the server declares a language there are no texts for */
const DEFAULT_SITE_LOCALE: SiteLocale = 'es';

function isSiteLocale(language: string): language is SiteLocale {
    return Object.hasOwn(messages, language);
}

/** The primary subtag of a declared language: 'en' for 'en-GB' */
function primaryLanguage(declared: string): string {
    return declared.split(/[-_]/, 1)[0]?.toLowerCase() ?? '';
}

export function resolveSiteLocale(declared: string): SiteLocale {
    const language = primaryLanguage(declared);

    return isSiteLocale(language) ? language : DEFAULT_SITE_LOCALE;
}

/**
 * The i18n instance for a page, in the language its root element declares. A language with no texts is
 * declared again as the one actually shown, so screen readers are not misled.
 */
export function createSiteI18n(root: HTMLElement): SiteI18n {
    const locale = resolveSiteLocale(root.lang);

    if (primaryLanguage(root.lang) !== locale) {
        root.lang = locale;
    }

    return createI18n({
        legacy: false,
        locale,
        fallbackLocale: 'en',
        messages,
    });
}
