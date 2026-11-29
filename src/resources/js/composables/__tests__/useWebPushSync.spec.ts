import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, reactive, type EffectScope } from 'vue';

type SharedProps = { webPush: { publicKey: string } | null; auth: { user: { id: string } | null } };

// Inertia 3 computes `props` from the page, so it is undefined until the root App has mounted
const page = reactive<{ props: SharedProps | undefined }>({ props: undefined });

const { syncThisDevice } = vi.hoisted(() => ({ syncThisDevice: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({ usePage: (): typeof page => page }));
vi.mock('@/utils/webPush', () => ({ syncThisDevice }));

const { useWebPushSync } = await import('../useWebPushSync');

describe('useWebPushSync', () => {
    let scope: EffectScope;

    beforeEach(() => {
        page.props = { webPush: null, auth: { user: null } };
        syncThisDevice.mockClear();
        scope = effectScope();
    });

    afterEach(() => {
        scope.stop();
    });

    it('checks this browser for each account that signs in on the tab, and only with push on', async () => {
        scope.run(() => useWebPushSync());
        expect(syncThisDevice).not.toHaveBeenCalled();

        page.props = { webPush: { publicKey: 'key' }, auth: { user: { id: 'user-a' } } };
        await nextTick();
        page.props = { webPush: { publicKey: 'key' }, auth: { user: { id: 'user-b' } } };
        await nextTick();
        page.props = { webPush: null, auth: { user: null } };
        await nextTick();

        expect(syncThisDevice.mock.calls).toEqual([
            ['key', 'user-a'],
            ['key', 'user-b'],
        ]);
    });

    it('checks once for visits that keep the same account and key', async () => {
        scope.run(() => useWebPushSync());

        for (let visit = 0; visit < 3; visit++) {
            // Every Inertia visit brings new props objects, even when nothing changed
            page.props = { webPush: { publicKey: 'key' }, auth: { user: { id: 'user-a' } } };
            await nextTick();
        }

        expect(syncThisDevice.mock.calls).toEqual([['key', 'user-a']]);
    });

    it('hands a new key for the same account to syncThisDevice, whose per-account mark decides', async () => {
        scope.run(() => useWebPushSync());

        page.props = { webPush: { publicKey: 'key' }, auth: { user: { id: 'user-a' } } };
        await nextTick();
        page.props = { webPush: { publicKey: 'new-key' }, auth: { user: { id: 'user-a' } } };
        await nextTick();

        // The call is made; syncThisDevice() does nothing when the account already synced this session
        expect(syncThisDevice.mock.calls).toEqual([
            ['key', 'user-a'],
            ['new-key', 'user-a'],
        ]);
    });

    it('does not check while impersonating, when an account is there but push is not offered', async () => {
        scope.run(() => useWebPushSync());

        // The server sends `webPush: null` while impersonating, with the target as the account
        page.props = { webPush: null, auth: { user: { id: 'target' } } };
        await nextTick();
        page.props = { webPush: null, auth: { user: { id: 'target' } } };
        await nextTick();

        expect(syncThisDevice).not.toHaveBeenCalled();

        // Back to the administrator's own account
        page.props = { webPush: { publicKey: 'key' }, auth: { user: { id: 'admin' } } };
        await nextTick();

        expect(syncThisDevice.mock.calls).toEqual([['key', 'admin']]);
    });

    it('waits for the page when it is called before Inertia has one, and syncs once the props arrive', async () => {
        page.props = undefined;

        expect(() => scope.run(() => useWebPushSync())).not.toThrow();
        expect(syncThisDevice).not.toHaveBeenCalled();

        page.props = { webPush: { publicKey: 'key' }, auth: { user: { id: 'user-a' } } };
        await nextTick();

        expect(syncThisDevice.mock.calls).toEqual([['key', 'user-a']]);
    });
});
