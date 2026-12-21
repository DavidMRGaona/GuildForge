import { onMounted, onUnmounted, readonly, ref } from 'vue';
import type { Ref, ShallowRef } from 'vue';

/**
 * Distance in pixels from the top of `container` to the top of its first descendant matching
 * `selector`, or `null` while it cannot be measured (not mounted yet, no such descendant, no
 * `ResizeObserver`).
 *
 * Meant to line up something outside a third-party widget with a part of it whose position
 * depends on settings (the calendar's day grid sits below a toolbar whose buttons take the
 * site's button size), instead of hard-coding that height. Measured again whenever the
 * container changes size, which it does when the part above grows or shrinks, and once the
 * web fonts have loaded.
 */
export function useDescendantOffset(
    container: Readonly<ShallowRef<HTMLElement | null>>,
    selector: string
): Readonly<Ref<number | null>> {
    const offset = ref<number | null>(null);
    let observer: ResizeObserver | null = null;

    function measure(): void {
        const element = container.value;
        const target = element?.querySelector(selector) ?? null;

        offset.value =
            element !== null && target !== null
                ? Math.round(
                      target.getBoundingClientRect().top - element.getBoundingClientRect().top
                  )
                : null;
    }

    onMounted(() => {
        if (typeof ResizeObserver === 'undefined' || container.value === null) {
            return;
        }

        observer = new ResizeObserver(measure);
        observer.observe(container.value);
        measure();
        void document.fonts?.ready.then(measure);
    });

    onUnmounted(() => {
        observer?.disconnect();
        observer = null;
    });

    return readonly(offset);
}
