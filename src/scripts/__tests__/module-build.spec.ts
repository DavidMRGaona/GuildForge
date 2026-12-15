// @vitest-environment node
import { resolve } from 'node:path';
import { build, resolveConfig } from 'vite';
import type { RolldownOutput } from 'rolldown';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PUBLISHED_SCRIPT } from '../build-file-names.mjs';

const fixtures = resolve(import.meta.dirname, 'fixtures');

async function buildFixture(name: string): Promise<RolldownOutput> {
    const output = await build({
        configFile: resolve(fixtures, name, 'vite.config.ts'),
        logLevel: 'silent',
        build: { write: false },
    });

    return (Array.isArray(output) ? output[0] : output) as RolldownOutput;
}

function pageCode(output: RolldownOutput): string {
    const page = output.output.find((item) => item.type === 'chunk' && item.isEntry);

    return page?.type === 'chunk' ? page.code : '';
}

describe('defineModuleConfig', () => {
    afterEach(() => {
        vi.unstubAllEnvs();
    });

    it('leaves a public entry of the core out of the bundle', async () => {
        const code = pageCode(await buildFixture('demo-module'));

        expect(code).toMatch(/from\s*"@\/utils\/datetime"/);
        expect(code).not.toContain('Europe/Madrid');
    });

    it('leaves a shared package out of the bundle', async () => {
        expect(pageCode(await buildFixture('demo-module'))).toMatch(/from\s*"@fullcalendar\/vue3"/);
    });

    it('bundles the libraries the core provides for module builds', async () => {
        expect(pageCode(await buildFixture('demo-module'))).not.toMatch(/from\s*"@lucide\/vue"/);
    });

    it('compiles type imports of the core sources, which never reach the bundle', async () => {
        expect(pageCode(await buildFixture('demo-module'))).not.toContain('@/types');
    });

    it('stops the build on a private import of the core sources', async () => {
        await expect(buildFixture('private-import-module')).rejects.toThrow(
            `"@/utils/icons" is not part of the core's public frontend API (src/resources/js/public-api.json): import a public entry or ask for it to be added`
        );
    });

    it('stops the build on a relative import of the core sources', async () => {
        await expect(buildFixture('relative-core-module')).rejects.toThrow(
            `is a file of the core's sources: import "@/composables/useNotifications" instead`
        );
    });

    it('stops the build on a package the module does not declare', async () => {
        await expect(buildFixture('undeclared-module')).rejects.toThrow(
            `"leaflet" is not a dependency of the module: declare leaflet in the module's package.json dependencies`
        );
    });

    it('stops the build on a subpath of a shared package the core does not share', async () => {
        await expect(buildFixture('subpath-module')).rejects.toThrow(
            `"@fullcalendar/vue3/locales/es" is not shared by the core`
        );
    });

    it('publishes every script under its hash alone', async () => {
        const output = await buildFixture('demo-module');
        const scripts = output.output
            .filter((item) => item.type === 'chunk')
            .map((item) => item.fileName);

        expect(PUBLISHED_SCRIPT).toBeInstanceOf(RegExp);
        expect(scripts.length).toBeGreaterThan(0);
        expect(scripts.filter((file) => !PUBLISHED_SCRIPT.test(file))).toEqual([]);
    });

    it('writes the manifest at the root of the output', async () => {
        const output = await buildFixture('demo-module');

        expect(output.output.map((item) => item.fileName)).toContain('manifest.json');
    });

    it('builds every script under resources/js/panel as an entry of its own', async () => {
        const output = await buildFixture('panel-module');
        const entries = output.output
            .filter((item) => item.type === 'chunk' && item.isEntry)
            .map((item) => (item.type === 'chunk' ? item.facadeModuleId : null))
            .map((id) => (id === null ? '' : id.split('panel-module/')[1]));

        expect(entries).toEqual(
            expect.arrayContaining([
                'resources/js/panel/scanner.ts',
                'resources/js/panel/forms/autofill.ts',
                'resources/js/pages/Demo.vue',
            ])
        );
        expect(entries.filter((entry) => entry.endsWith('.md'))).toEqual([]);
    });

    it('lists the panel scripts in the manifest under their path', async () => {
        const output = await buildFixture('panel-module');
        const manifest = output.output.find((item) => item.fileName === 'manifest.json');
        const source = manifest?.type === 'asset' ? String(manifest.source) : '{}';
        const entries = JSON.parse(source) as Record<string, { file: string; isEntry?: boolean }>;

        expect(entries['resources/js/panel/scanner.ts']?.isEntry).toBe(true);
        expect(entries['resources/js/panel/forms/autofill.ts']?.file).toMatch(/\.js$/);
    });

    it('lets a panel script share the module own code with its pages', async () => {
        const output = await buildFixture('panel-module');
        const scanner = output.output.find(
            (item) => item.type === 'chunk' && item.facadeModuleId?.endsWith('panel/scanner.ts')
        );

        expect(scanner?.type === 'chunk' ? scanner.code : '').not.toMatch(/from\s*"vue"/);
    });

    it('stops the build when a panel script imports a shared package', async () => {
        await expect(buildFixture('panel-shared-module')).rejects.toThrow(
            `resources/js/panel/scanner.ts reaches "vue", which the site gets through its import map: the panel has none, so a panel script bundles what it needs and imports neither a shared package nor the core's public API`
        );
    });

    it('stops the build when a panel script reaches the core public API through another file', async () => {
        await expect(buildFixture('panel-transitive-module')).rejects.toThrow(
            `resources/js/panel/scanner.ts reaches "@/utils/datetime"`
        );
    });

    it('writes into the module with MODULE_STANDALONE_OUTPUT, into the core otherwise', async () => {
        const configFile = resolve(fixtures, 'demo-module', 'vite.config.ts');

        const core = await resolveConfig({ configFile, logLevel: 'silent' }, 'build');
        vi.stubEnv('MODULE_STANDALONE_OUTPUT', 'true');
        const standalone = await resolveConfig({ configFile, logLevel: 'silent' }, 'build');

        expect(core.build.outDir).toBe(
            resolve(import.meta.dirname, '../../public/build/modules/demo-module')
        );
        expect(core.base).toBe('/build/modules/demo-module/');
        expect(standalone.build.outDir).toBe(resolve(fixtures, 'demo-module/public/build'));
        expect(standalone.base).toBe('/');
    });
});
