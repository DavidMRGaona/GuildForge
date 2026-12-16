import { readdirSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { EDITOR_IMAGE_TYPES } from '@/utils/richText';

/**
 * core#968: the site only takes images whose metadata it can remove. iOS Safari hands the page a JPEG
 * instead of the camera's HEIC only when the file input names the types it takes, so every image input
 * lists concrete types: never `image/*`, never HEIC, AVIF, TIFF or BMP.
 */
const ROOT = resolve(import.meta.dirname, '../..');
const TAKEN = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

function vueFiles(directory: string): string[] {
    return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const path = join(directory, entry.name);

        if (entry.isDirectory()) {
            return entry.name === '__tests__' ? [] : vueFiles(path);
        }

        return entry.name.endsWith('.vue') ? [path] : [];
    });
}

const fileInputs = vueFiles(ROOT)
    .map((path) => ({ path: relative(ROOT, path), source: readFileSync(path, 'utf8') }))
    .filter(({ source }) => source.includes('type="file"'));

describe('image file inputs', () => {
    it('finds the web forms that upload images', () => {
        expect(fileInputs.map(({ path }) => path).sort()).toEqual([
            'components/form/RichTextEditor.vue',
            'components/profile/ProfileHeader.vue',
            'components/profileEditor/ProfileBannerField.vue',
            'components/proposals/ProposalImageField.vue',
        ]);
    });

    it.each(fileInputs)('$path names only the concrete types the site takes', ({ source }) => {
        expect(source).toMatch(/\s:?accept="/);
        expect(source).not.toContain('image/*');

        for (const type of source.match(/image\/[a-z0-9.+-]+/g) ?? []) {
            expect(TAKEN).toContain(type);
        }
    });

    it('gives the editors the same list', () => {
        expect([...EDITOR_IMAGE_TYPES]).toEqual(TAKEN);
    });
});
