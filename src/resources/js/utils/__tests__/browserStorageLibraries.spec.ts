// @vitest-environment node
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * The cookie policy lists what the site keeps in the browser (BrowserList::ofTheCore(), core#1307),
 * libraries included. A library of the site's pages that starts using the browser's storage, or one
 * that already did with a new key, fails here until the list says it.
 */
const ROOT = resolve(import.meta.dirname, '../../../..');
const STORAGE = /\b(?:localStorage|sessionStorage|indexedDB)\b/;

/** The ones that keep something, each with its own test below */
const KEEPING = ['@inertiajs/core', 'pusher-js'];
/** They only mention it in their development tools, which the production build leaves out */
const DEVELOPMENT_ONLY = [
    '@unhead/bundler',
    '@vue/devtools-api',
    '@vue/devtools-kit',
    'unhead',
    'vue-i18n',
];
/** Thousands of files, one per icon or typeface, and no code of their own */
const WITHOUT_CODE = /^@fontsource\/|^@lucide\/vue$/;

interface Manifest {
    dependencies?: Record<string, string>;
}

function manifest(folder: string): Manifest {
    return JSON.parse(readFileSync(join(folder, 'package.json'), 'utf8')) as Manifest;
}

/** The site's dependencies and theirs, each once, by the folder npm put them in */
function libraries(): Map<string, string> {
    const found = new Map<string, string>();
    const pending = Object.keys(manifest(ROOT).dependencies ?? {});

    for (let name = pending.pop(); name !== undefined; name = pending.pop()) {
        const folder = join(ROOT, 'node_modules', name);

        if (
            !found.has(name) &&
            !WITHOUT_CODE.test(name) &&
            existsSync(join(folder, 'package.json'))
        ) {
            found.set(name, folder);
            pending.push(...Object.keys(manifest(folder).dependencies ?? {}));
        }
    }

    return found;
}

/** Whether a script of the library names the browser's storage: it stops at the first one */
function mentionsStorage(folder: string): boolean {
    return readdirSync(folder, { recursive: true, encoding: 'utf8' })
        .filter((path) => /\.(?:c|m)?js$/.test(path) && !/(?:^|\/)node_modules\//.test(path))
        .some((path) => STORAGE.test(readFileSync(join(folder, path), 'utf8')));
}

function unique(code: string, pattern: RegExp): string[] {
    return [...new Set([...code.matchAll(pattern)].map((match) => match[1] ?? ''))].sort();
}

describe('what the libraries keep in the browser', () => {
    it('is only kept by the ones the cookie policy knows', () => {
        const keeping = [...libraries()]
            .filter(([, folder]) => mentionsStorage(folder))
            .map(([name]) => name)
            .sort();

        expect(keeping).toEqual([...KEEPING, ...DEVELOPMENT_ONLY].sort());
    }, 60_000);

    it('is, for Inertia, the mark of a reload and the key of the encrypted history', () => {
        const code = readFileSync(join(ROOT, 'node_modules/@inertiajs/core/dist/index.js'), 'utf8');

        expect(unique(code, /SessionStorage\.set\(([^,]+),/g)).toEqual([
            'SessionStorage.locationVisitKey',
            'historySessionStorageKeys.key',
        ]);
        expect(code).toContain('locationVisitKey = "inertiaLocationVisit"');
        expect(code).toContain('key: "historyKey"');
    });

    it('is, for pusher-js, the last transport that worked', () => {
        const code = readFileSync(join(ROOT, 'node_modules/pusher-js/dist/web/pusher.js'), 'utf8');

        expect(unique(code, /storage\[([^\]]+)\]\s*=/g)).toEqual([
            'getTransportCacheKey(usingTLS)',
        ]);
        expect(code).toContain("return 'pusherTransport' +");
    });
});
