import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
    MODULE_PALETTE_COLOURS,
    MODULE_PALETTE_SCALES,
    missingModulePaletteVariables,
    modulePaletteCss,
    modulePaletteVariables,
} from '../module-palette.mjs';
import { profileBadgeColourClasses } from '@/utils/profileBadges';

const SRC = resolve(import.meta.dirname, '../..');

function read(path: string): string {
    return readFileSync(resolve(SRC, path), 'utf8');
}

describe('module palette', () => {
    it('guarantees every tone from 50 to 950 of each scale, and white and black', () => {
        expect(modulePaletteVariables()).toHaveLength(
            MODULE_PALETTE_SCALES.length * 11 + MODULE_PALETTE_COLOURS.length
        );
        expect(modulePaletteVariables()).toContain('--color-teal-700');
        expect(modulePaletteVariables()).toContain('--color-red-950');
        expect(modulePaletteVariables()).toContain('--color-slate-50');
        expect(modulePaletteVariables()).toContain('--color-white');
        expect(modulePaletteVariables()).toContain('--color-black');
    });

    it('covers every profile badge colour, which modules draw with these variables', () => {
        // A superset: a scale may be added for modules without being a badge colour
        expect(MODULE_PALETTE_SCALES).toEqual(
            expect.arrayContaining(Object.keys(profileBadgeColourClasses))
        );
    });

    it('is written out in module-palette.css with the values of the installed Tailwind', () => {
        // Out of date after changing the list or upgrading Tailwind: run `npm run palette:css`
        expect(read('resources/css/module-palette.css')).toBe(
            modulePaletteCss(read('node_modules/tailwindcss/theme.css'))
        );
    });

    it('is imported by the site stylesheet', () => {
        expect(read('resources/css/app.css')).toMatch(/^@import '\.\/module-palette\.css';$/m);
    });
});

describe('missingModulePaletteVariables', () => {
    const declarations = (names: string[]): string =>
        names.map((name) => `${name}:oklch(50% .1 100)`).join(';');

    it('accepts a stylesheet that declares every variable on :root', () => {
        const css = `@layer theme{:root,:host{--font-sans:Inter;${declarations(modulePaletteVariables())}}}`;

        expect(missingModulePaletteVariables(css)).toEqual([]);
    });

    it('names the variables a stylesheet does not declare', () => {
        const names = modulePaletteVariables().filter(
            (name) => name !== '--color-teal-500' && name !== '--color-red-50'
        );
        const css = `:root,:host{${declarations(names)}}`;

        // --color-red-500 is declared, and it is not --color-red-50
        expect(missingModulePaletteVariables(css)).toEqual(['--color-red-50', '--color-teal-500']);
    });

    it('does not count a reference or a declaration outside :root', () => {
        const css =
            `:root,:host{--x:var(--color-teal-500)}` +
            `.badge{${declarations(['--color-teal-700'])}}`;

        expect(missingModulePaletteVariables(css)).toEqual(
            expect.arrayContaining(['--color-teal-500', '--color-teal-700'])
        );
    });
});
