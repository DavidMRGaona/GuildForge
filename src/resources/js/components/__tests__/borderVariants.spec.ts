import { readdirSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * core#1352: the site's border colours are classes of its own sheet, not theme tokens, so Tailwind
 * generates no variant of them. One the sheet does not write itself (`md:border-default`) does nothing,
 * and the border takes the text's colour, black or white. The colour goes without a variant, and the
 * border's side or width with it.
 */
const ROOT = resolve(import.meta.dirname, '../..');
const SHEET = readFileSync(resolve(ROOT, '../css/app.css'), 'utf8');

function vueFiles(directory: string): string[] {
    return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const path = join(directory, entry.name);

        if (entry.isDirectory()) {
            return entry.name === '__tests__' ? [] : vueFiles(path);
        }

        return entry.name.endsWith('.vue') ? [path] : [];
    });
}

const variants = vueFiles(ROOT).flatMap((file) =>
    [...readFileSync(file, 'utf8').matchAll(/[\w-]+:border-(?:default|strong)\b/g)].map(
        ([name]) => ({ path: relative(ROOT, file), name })
    )
);

describe('variants of the border colours', () => {
    it('finds the ones the site uses', () => {
        expect(variants.length).toBeGreaterThan(0);
    });

    it.each(variants)('$path: $name is in the sheet', ({ name }) => {
        expect(SHEET).toContain(`.${name.replace(':', '\\:')}`);
    });
});
