import { readdirSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * core#1179: the field being typed in is marked once, with the site's ring. A field that draws its own
 * mark takes the browser's outline away, or two borders show; and one that takes it away needs a ring with
 * a width, since `focus:ring-<colour>` alone draws nothing and leaves only a border of one pixel.
 */
const ROOT = resolve(import.meta.dirname, '../..');
const NOT_TYPED_IN = /\btype="(?:checkbox|radio|hidden|file|range)"/;

/** Fields inside a box that draws the ring for them (`focus-within`). */
const RING_ON_THE_BOX = [
    'components/form/FormTagsInput.vue',
    'components/profileEditor/ProfileHandleField.vue',
];

function vueFiles(directory: string): string[] {
    return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const path = join(directory, entry.name);

        if (entry.isDirectory()) {
            return entry.name === '__tests__' ? [] : vueFiles(path);
        }

        return entry.name.endsWith('.vue') ? [path] : [];
    });
}

interface Field {
    path: string;
    line: number;
    classes: string;
}

/** The classes of every field: its own, and those of the constants of the component it names. */
const fields: Field[] = vueFiles(ROOT).flatMap((file) => {
    const source = readFileSync(file, 'utf8');

    return [...source.matchAll(/<(?:input|textarea)\b(?:[^>"]|"[^"]*")*>/g)]
        .filter(([tag]) => !NOT_TYPED_IN.test(tag))
        .map((match) => {
            const constants = [...match[0].matchAll(/:class="\[?(\w+)/g)].map(
                ([, name]) => new RegExp(`const ${name} =\\s*'([^']*)'`).exec(source)?.[1] ?? ''
            );

            return {
                path: relative(ROOT, file),
                line: source.slice(0, match.index).split('\n').length,
                classes: [match[0], ...constants].join(' '),
            };
        });
});

const marked = fields.filter(({ classes }) => /\bfocus(?:-visible)?:/.test(classes));

describe('fields being typed in', () => {
    it('finds the fields of the site', () => {
        expect(marked.length).toBeGreaterThan(40);
    });

    it.each(marked)("$path:$line leaves out the browser's outline", ({ classes }) => {
        expect(classes).toMatch(/\bfocus(?:-visible)?:outline-none\b/);
    });

    it.each(marked.filter(({ path }) => !RING_ON_THE_BOX.includes(path)))(
        '$path:$line draws a ring that can be seen',
        ({ classes }) => {
            expect(classes).toMatch(/\bfocus(?:-visible)?:ring-2\b/);
        }
    );

    it.each(RING_ON_THE_BOX)('%s draws the ring on its box', (path) => {
        expect(readFileSync(join(ROOT, path), 'utf8')).toContain('focus-within:ring-2');
    });
});
