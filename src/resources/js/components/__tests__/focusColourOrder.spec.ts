import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { compile } from 'tailwindcss';
import { beforeAll, describe, expect, it } from 'vitest';

/**
 * The compiled sheet, in the order a browser reads it: a field with an error that has the focus carries the
 * site's colour and the error's one, equally specific, so the one written later wins (core#1185).
 */
const SHEET = resolve(import.meta.dirname, '../../../css/app.css');
const require = createRequire(SHEET);
const PRIMARY = ['primary', 'primary-500', 'primary-600'];

let sheet = '';

const rule = (state: string, utility: string): string =>
    `.${state}\\:${utility} {\n    &:${state} {`;

/** Where the last rule for the utility starts, written by Tailwind or by hand. */
const lastRule = (state: string, utility: string): number =>
    Math.max(
        sheet.lastIndexOf(rule(state, utility)),
        sheet.lastIndexOf(`.${state}\\:${utility}:${state} {`),
        sheet.lastIndexOf(`.${state}\\:${utility}:${state},`)
    );

beforeAll(async () => {
    const pathOf = (id: string, base: string): string => {
        if (id.startsWith('.')) return resolve(base, id);

        return require.resolve(id === 'tailwindcss' ? 'tailwindcss/index.css' : id);
    };
    const compiler = await compile(await readFile(SHEET, 'utf8'), {
        base: dirname(SHEET),
        loadStylesheet: async (id, base) => {
            const path = pathOf(id, base);

            return { path, base: dirname(path), content: await readFile(path, 'utf8') };
        },
        loadModule: async (id, base) => {
            const path = pathOf(id, base);

            return { path, base: dirname(path), module: (await import(path)).default };
        },
    });

    sheet = compiler.build(
        ['focus', 'focus-visible'].flatMap((state) =>
            ['ring', 'border'].flatMap((utility) =>
                [...PRIMARY, 'error'].map((colour) => `${state}:${utility}-${colour}`)
            )
        )
    );
});

describe.each(['focus', 'focus-visible'])('%s on a field with an error', (state) => {
    describe.each(['ring', 'border'])('%s', (utility) => {
        it.each(PRIMARY)("stays the error's colour next to %s", (colour) => {
            const primary = lastRule(state, `${utility}-${colour}`);

            expect(primary).toBeGreaterThan(-1);
            expect(lastRule(state, `${utility}-error`)).toBeGreaterThan(primary);
        });
    });
});
