import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, useTemplateRef } from 'vue';
import type { Ref, VNode } from 'vue';
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { useDescendantOffset } from '../useDescendantOffset';

const observers: FakeResizeObserver[] = [];

class FakeResizeObserver {
    readonly observed: Element[] = [];
    disconnected = false;

    constructor(private readonly callback: () => void) {
        observers.push(this);
    }

    observe(element: Element): void {
        this.observed.push(element);
    }

    disconnect(): void {
        this.disconnected = true;
    }

    trigger(): void {
        this.callback();
    }
}

/** Top of the container and of the grid inside it, read by the fake bounding boxes */
let containerTop = 0;
let gridTop = 0;

function rect(top: number): DOMRect {
    return { top, bottom: top, left: 0, right: 0, width: 0, height: 0, x: 0, y: top } as DOMRect;
}

function mountHost(withGrid = true): VueWrapper & { offset: () => number | null } {
    const result: { offset: Readonly<Ref<number | null>> | null } = { offset: null };

    const Host = defineComponent({
        setup(): () => VNode {
            const container = useTemplateRef<HTMLElement>('container');
            result.offset = useDescendantOffset(container, '.grid');

            return () =>
                h('div', { ref: 'container' }, [
                    h('div', { class: 'toolbar' }),
                    withGrid ? h('div', { class: 'grid' }) : null,
                ]);
        },
    });

    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
        this: HTMLElement
    ) {
        return rect(this.classList.contains('grid') ? gridTop : containerTop);
    });

    const wrapper = mount(Host, { attachTo: document.body });

    return Object.assign(wrapper, { offset: () => result.offset?.value ?? null });
}

let wrapper: (VueWrapper & { offset: () => number | null }) | null = null;

beforeEach(() => {
    observers.length = 0;
    containerTop = 100;
    gridTop = 164;
    vi.stubGlobal('ResizeObserver', FakeResizeObserver);
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('useDescendantOffset', () => {
    it('measures how far down the container the part starts', () => {
        wrapper = mountHost();

        expect(wrapper.offset()).toBe(64);
    });

    it('measures again when the container changes size', () => {
        wrapper = mountHost();

        gridTop = 172;
        observers[0]?.trigger();

        expect(wrapper.offset()).toBe(72);
    });

    it('observes the container and lets it go when unmounted', () => {
        wrapper = mountHost();
        const observer = observers[0];

        expect(observer?.observed).toEqual([wrapper.element]);

        wrapper.unmount();
        wrapper = null;

        expect(observer?.disconnected).toBe(true);
    });

    it('has no answer without the part or without ResizeObserver', () => {
        wrapper = mountHost(false);
        expect(wrapper.offset()).toBeNull();
        wrapper.unmount();

        vi.stubGlobal('ResizeObserver', undefined);
        wrapper = mountHost();
        expect(wrapper.offset()).toBeNull();
    });
});
