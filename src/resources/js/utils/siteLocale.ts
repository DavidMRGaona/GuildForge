/**
 * The site's language (core#1101). The server is the one that decides it, from the application's locale,
 * and declares it in <html lang>; the browser follows. Module translations are merged per language into
 * the same instance, so they follow too.
 */
import { createI18n, type I18n } from 'vue-i18n';

import en from '@/locales/en';
import es from '@/locales/es';

const messages = { es, en };

/** A language the site has texts for */
export type SiteLanguage = keyof typeof messages;

/** A composition API instance (`locale` is a ref); its messages are not typed key by key */
type SiteI18n = I18n<
    Record<string, never>,
    Record<string, never>,
    Record<string, never>,
    string,
    false
>;

/** Shown when the server declares a language there are no texts for */
const DEFAULT_SITE_LANGUAGE: SiteLanguage = 'es';

function isSiteLanguage(language: string): language is SiteLanguage {
    return Object.hasOwn(messages, language);
}

/** The primary subtag of a declared language: 'en' for 'en-GB' */
export function primaryLanguage(declared: string): string {
    return declared.split(/[-_]/, 1)[0]?.toLowerCase() ?? '';
}

export function resolveSiteLanguage(declared: string): SiteLanguage {
    const language = primaryLanguage(declared);

    return isSiteLanguage(language) ? language : DEFAULT_SITE_LANGUAGE;
}

/**
 * The locale the site speaks and formats with: the declared tag when there are texts for its language, so
 * a region keeps its way of writing dates ('en-GB' puts the day first), else the language alone.
 */
export function resolveSiteLocale(declared: string): string {
    const language = resolveSiteLanguage(declared);

    if (primaryLanguage(declared) !== language) {
        return language;
    }

    try {
        return Intl.getCanonicalLocales(declared.replaceAll('_', '-'))[0] ?? language;
    } catch {
        return language;
    }
}

/**
 * The i18n instance for a page, in the language its root element declares. A language with no texts is
 * declared again as the one actually shown, so screen readers are not misled. A text missing in one
 * language is shown in the other, never as its raw key.
 */
export function createSiteI18n(root: HTMLElement): SiteI18n {
    const language = resolveSiteLanguage(root.lang);
    const locale = resolveSiteLocale(root.lang);

    if (primaryLanguage(root.lang) !== language) {
        root.lang = locale;
    }

    return createI18n({
        legacy: false,
        locale,
        fallbackLocale: language === 'es' ? 'en' : 'es',
        // Its own catalogue: loading module texts into one instance must not change the next
        messages: { ...messages },
    });
}
