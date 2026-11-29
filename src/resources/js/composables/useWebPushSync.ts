import { watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { syncThisDevice } from '@/utils/webPush';
import type { WebPushSharedProps } from '@/types/webPush';

/**
 * Keeps the site told about this browser's push subscription (core#803): once per session, while
 * push is on and someone is signed in. It never asks for permission; turning push on is a click
 * of the person's own (core#804).
 */
export function useWebPushSync(): void {
    const page = usePage();

    // Called again only when the account or the key changes (another one signing in on this tab):
    // each source is compared on its own, so visits that keep both never call it again. Whether a
    // call does anything is syncThisDevice()'s: its mark is per account and session, so a new key
    // for an account already synced in this tab waits for the next session.
    // Called from the root component's setup, before Inertia has a page: `props` is undefined
    // until then, and the watcher runs again once it arrives.
    watch(
        [
            (): string | null =>
                (page.props?.webPush as WebPushSharedProps | null | undefined)?.publicKey ?? null,
            (): string | null =>
                (page.props?.auth as { user?: { id: string } | null } | undefined)?.user?.id ??
                null,
        ],
        ([publicKey, userId]) => {
            if (publicKey !== null && userId !== null) {
                void syncThisDevice(publicKey, userId);
            }
        },
        { immediate: true }
    );
}
