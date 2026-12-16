import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ERROR_REPEAT_WINDOW_MS,
    MAX_ERRORS_PER_TAB,
    cleanErrorPayload,
    errorShape,
    resetErrorLimitsForTests,
} from '../errors';

const ORIGIN = 'https://example.test';
const PAGE = { path: '/eventos', component: 'Events/Index', module: 'core', audience: 'guest' };

function payload(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        version: 1,
        website: 'site',
        eventId: 'e1',
        timestamp: 1,
        name: 'TypeError',
        message: "Cannot read properties of undefined (reading 'secret@example.org')",
        stack: [
            "TypeError: Cannot read properties of undefined (reading 'x')",
            `    at render (${ORIGIN}/build/abc.js:10:20)`,
            `    at run (${ORIGIN}/build/modules/forum/def.js:3:4)`,
        ].join('\n'),
        handled: false,
        url: '/stale',
        id: 's',
        salt: 'x',
        screen: '1x1',
        language: 'es',
        release: '',
        environment: 'production',
        tags: {},
        ...overrides,
    };
}

function clean(
    overrides: Record<string, unknown> = {},
    now = 1000,
    explicit = false
): Record<string, unknown> | false {
    return cleanErrorPayload(payload(overrides), PAGE, { origin: ORIGIN, now, explicit }) as
        Record<string, unknown> | false;
}

describe('error reports', () => {
    beforeEach(() => {
        resetErrorLimitsForTests();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    describe('message', () => {
        it('never leaves as written, whatever it carries', () => {
            const secrets = [
                'Cannot read properties of undefined (reading "token=abc123")',
                'user@example.org could not be saved',
                'Failed to fetch https://example.test/reset/TOKEN123?email=a@b.co',
                'Hola, esto lo escribió alguien: contraseña 4455',
            ];

            for (const [index, message] of secrets.entries()) {
                resetErrorLimitsForTests();
                const result = clean({ message, name: 'Error' }, 1000 + index);
                expect(result).not.toBe(false);
                const text = JSON.stringify(result);
                for (const leak of [
                    'abc123',
                    'user@',
                    'TOKEN123',
                    'a@b.co',
                    'contraseña',
                    '4455',
                ]) {
                    expect(text).not.toContain(leak);
                }
            }
        });

        it('is a fixed phrase for a known shape and the type alone for anything else', () => {
            expect(errorShape("Cannot read properties of undefined (reading 'x')")).toBe(
                'Cannot read properties of undefined'
            );
            expect(errorShape('foo is not a function')).toBe('Is not a function');
            expect(errorShape('Failed to fetch')).toBe('Network request failed');
            expect(errorShape('Loading chunk 17 failed.')).toBe('Loading a chunk failed');
            expect(errorShape('some text a person typed')).toBe('');
            expect(errorShape(undefined)).toBe('');

            const unknown = clean({ message: 'some text a person typed' }) as Record<
                string,
                unknown
            >;
            expect(unknown.message).toBe('TypeError');
        });

        it('keeps the type only when it looks like a type', () => {
            const odd = clean({ name: 'a@b.co is bad' }) as Record<string, unknown>;
            expect(odd.name).toBe('Error');
        });
    });

    describe('stack', () => {
        it('keeps only the site own frames, without query, fragment or arguments', () => {
            const result = clean({
                stack: [
                    'TypeError: x',
                    `    at render (${ORIGIN}/build/abc.js?token=1#frag:10:20)`,
                    `    at other (https://cdn.example.org/lib.js:1:1)`,
                    `    at run (${ORIGIN}/build/modules/forum/def.js:3:4)`,
                    `    at ext (chrome-extension://abc/content.js:1:1)`,
                ].join('\n'),
            }) as Record<string, unknown>;

            expect(result.stack).toBe('at /build/abc.js:10:20\nat /build/modules/forum/def.js:3:4');
            expect(String(result.stack)).not.toContain('cdn.example.org');
            expect(String(result.stack)).not.toContain('token');
        });

        it('reads Firefox and Safari frames too', () => {
            const result = clean({
                stack: `render@${ORIGIN}/build/abc.js:10:20\n@${ORIGIN}/build/modules/a/b.js:1:2`,
            }) as Record<string, unknown>;

            expect(result.stack).toBe('at /build/abc.js:10:20\nat /build/modules/a/b.js:1:2');
        });

        it('drops an error whose top frame is not the site own', () => {
            expect(
                clean({
                    stack: `Error\n    at x (chrome-extension://abc/c.js:1:1)\n    at y (${ORIGIN}/build/a.js:1:1)`,
                })
            ).toBe(false);
            expect(clean({ stack: `Error\n    at x (https://cdn.example.org/a.js:1:1)` })).toBe(
                false
            );
            // Not a build script of the site
            expect(clean({ stack: `Error\n    at x (${ORIGIN}/inline.js:1:1)` })).toBe(false);
        });

        it('drops `Script error.` and errors with nothing to show', () => {
            expect(clean({ name: 'Error', message: 'Script error.', stack: '' })).toBe(false);
            expect(clean({ stack: '' })).toBe(false);
        });

        it('lets code that reports an error itself send it without a stack, with its type only', () => {
            const result = clean({ stack: '' }, 1000, true) as Record<string, unknown>;

            expect(result.stack).toBe('');
            expect(result.name).toBe('TypeError');
        });
    });

    describe('payload', () => {
        it('carries the clean page, the module and the audience, never the stale address', () => {
            const result = clean() as Record<string, unknown>;

            expect(result.url).toBe('/eventos');
            expect(result.tags).toEqual({
                module: 'core',
                page: 'Events/Index',
                audience: 'guest',
            });
            expect(result.fingerprint).toEqual([
                'TypeError',
                'Cannot read properties of undefined',
                '/build/abc.js:10:20',
            ]);
            expect(result.website).toBe('site');
            expect(result.eventId).toBe('e1');
            expect(Object.keys(result).sort()).toEqual(
                [
                    'environment',
                    'eventId',
                    'fingerprint',
                    'handled',
                    'id',
                    'language',
                    'message',
                    'name',
                    'release',
                    'salt',
                    'screen',
                    'stack',
                    'tags',
                    'timestamp',
                    'url',
                    'version',
                    'website',
                ].sort()
            );
        });
    });

    describe('limits', () => {
        it('sends one report per error and page within the window, then again after it', () => {
            expect(clean({}, 1000)).not.toBe(false);
            expect(clean({}, 1000 + 1000)).toBe(false);
            expect(clean({}, 1000 + ERROR_REPEAT_WINDOW_MS - 1)).toBe(false);
            expect(clean({}, 1000 + ERROR_REPEAT_WINDOW_MS)).not.toBe(false);
        });

        it('tells errors apart by type, shape, place and page', () => {
            expect(clean({}, 1000)).not.toBe(false);
            expect(clean({ name: 'RangeError' }, 1001)).not.toBe(false);
            expect(clean({ message: 'Failed to fetch' }, 1002)).not.toBe(false);
            expect(
                cleanErrorPayload(
                    payload(),
                    { ...PAGE, path: '/foro' },
                    { origin: ORIGIN, now: 1003 }
                )
            ).not.toBe(false);
        });

        it('stops a loop of different errors at the cap of the tab', () => {
            let sent = 0;
            for (let line = 1; line <= MAX_ERRORS_PER_TAB + 10; line++) {
                const result = clean(
                    { stack: `Error\n    at x (${ORIGIN}/build/a.js:${line}:1)` },
                    1000 + line
                );
                if (result !== false) {
                    sent++;
                }
            }

            expect(sent).toBe(MAX_ERRORS_PER_TAB);
        });

        it('keeps counting across the tab reloads', () => {
            expect(clean({}, 1000)).not.toBe(false);
            // A new page load of the same tab reads what the storage kept
            expect(clean({}, 2000)).toBe(false);
        });
    });
    describe('hardening', () => {
        it('lets only known type names and `…Error` or `…Exception` names leave', () => {
            const name = (value: unknown): unknown => {
                resetErrorLimitsForTests();

                return (clean({ name: value }) as Record<string, unknown>).name;
            };

            expect(name('RangeError')).toBe('RangeError');
            expect(name('ChunkLoadError')).toBe('ChunkLoadError');
            expect(name('DOMException')).toBe('DOMException');
            expect(name('abcdefghijklmnopqrstuvwxyz0123456789ABCDEF')).toBe('Error');
            expect(name('Tok3nSecretValueXyz')).toBe('Error');
            expect(name('A'.repeat(50) + 'Error')).toBe('Error');
            expect(name({ toString: () => 'x' })).toBe('Error');
        });

        it('does not take the header line of a stack for a frame', () => {
            const header = `TypeError: failed at ${ORIGIN}/build/x.js:1:2`;
            const result = clean({
                stack: `${header}\n    at y (https://cdn.example.org/l.js:1:1)`,
            });

            expect(result).toBe(false);
        });

        it('counts the site own scripts of the panel only for the panel', () => {
            const stack = `Error\n    at x (${ORIGIN}/js/filament/support/support.js:5:6)\n    at y (${ORIGIN}/livewire-abc123/livewire.min.js?id=1:2:3)\n    at z (${ORIGIN}/js/admin/time-picker.js:1:1)`;

            expect(clean({ stack })).toBe(false);

            const panel = cleanErrorPayload(payload({ stack }), PAGE, {
                origin: ORIGIN,
                panel: true,
                now: 1000,
            }) as Record<string, unknown>;
            expect(panel.stack).toBe(
                'at /js/filament/support/support.js:5:6\nat /livewire-abc123/livewire.min.js:2:3\nat /js/admin/time-picker.js:1:1'
            );
            // Not any path of the origin
            expect(
                cleanErrorPayload(
                    payload({ stack: `Error\n    at x (${ORIGIN}/uploads/a.js:1:1)` }),
                    PAGE,
                    { origin: ORIGIN, panel: true, now: 2000 }
                )
            ).toBe(false);
        });
    });

    describe('limits when the storage fails', () => {
        it('sends nothing when the value cannot be written', () => {
            const spy = vi.spyOn(window.sessionStorage, 'setItem').mockImplementation(() => {
                throw new Error('quota');
            });

            try {
                expect(clean({}, 1000)).toBe(false);
                expect(clean({}, 1000 + ERROR_REPEAT_WINDOW_MS * 2)).toBe(false);
            } finally {
                spy.mockRestore();
            }
        });

        it('sends nothing when the value cannot be read', () => {
            const spy = vi.spyOn(window.sessionStorage, 'getItem').mockImplementation(() => {
                throw new Error('denied');
            });

            try {
                expect(clean({}, 1000)).toBe(false);
            } finally {
                spy.mockRestore();
            }
        });

        it('sends nothing when the stored value is not ours', () => {
            for (const value of [
                'not json',
                '{"count":"x","seen":{}}',
                '{"count":1}',
                'null',
                '[]',
            ]) {
                window.sessionStorage.setItem('usage-analytics-errors', value);
                expect(clean({}, 1000)).toBe(false);
            }
        });

        it('sends nothing without storage at all', () => {
            vi.spyOn(window, 'sessionStorage', 'get').mockImplementation(() => {
                throw new Error('disabled');
            });

            expect(clean({}, 1000)).toBe(false);
        });
    });
});
