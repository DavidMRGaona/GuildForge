type Translate = (key: string, named: Record<string, unknown>, plural: number) => string;

/**
 * «Ana», «Ana y Luis», «Ana, Luis y Eva» or «Ana, Luis y 2 más»: the others of a conversation by
 * their public names, in the page's language. Nobody left gives «Solo tú».
 */
export function peopleNames(
    names: readonly string[],
    more: number,
    locale: string,
    t: Translate
): string {
    if (names.length === 0) {
        return more > 0
            ? t('messaging.peopleCount', { count: more }, more)
            : t('messaging.onlyYou', {}, 1);
    }
    if (more > 0) {
        return t('messaging.peopleMore', { names: names.join(', '), count: more }, more);
    }

    return new Intl.ListFormat(locale, { style: 'long', type: 'conjunction' }).format(names);
}
