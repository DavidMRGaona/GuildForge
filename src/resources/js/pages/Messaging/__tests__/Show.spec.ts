import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive, type VNode } from 'vue';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import Show from '../Show.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { MessagingPerson, MessagingShowPageProps } from '@/types/messaging';

interface VisitOptions {
    preserveScroll?: boolean;
    onSuccess?: () => void;
}

const router = vi.hoisted(() => ({ post: vi.fn() }));
const page = reactive<{ url: string; props: Record<string, unknown> }>({
    url: '/mensajes/c1',
    props: {},
});
const notifications = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router,
    usePage: (): typeof page => page,
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup(props, { slots }): () => VNode {
            return () => h('a', { href: props.href }, slots.default?.());
        },
    }),
}));
vi.mock('@/composables/useNotifications', () => ({
    useNotifications: (): typeof notifications => notifications,
}));

function person(name: string): MessagingPerson {
    return {
        name,
        avatarUrl: null,
        handle: name.toLowerCase(),
        profileUrl: null,
        erased: false,
    };
}

function props(overrides: Partial<MessagingShowPageProps> = {}): MessagingShowPageProps {
    return {
        conversation: {
            id: 'c1',
            kind: 'free',
            title: null,
            others: [person('Ana')],
            canManagePeople: false,
        },
        thread: {
            conversationId: 'c1',
            entries: [],
            hasOlder: false,
            lastNumber: 0,
            canWrite: true,
            refusal: null,
            maxLength: 4000,
        },
        canAddPeople: false,
        roomLeft: 0,
        canBlock: true,
        ...overrides,
    };
}

function mountShow(overrides: Partial<MessagingShowPageProps> = {}): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(Show, {
        props: props(overrides),
        attachTo: document.body,
        global: {
            plugins: [i18n],
            stubs: { ConversationThread: true, AddPeopleDialog: true, Teleport: true },
        },
    });
}

async function openMenu(wrapper: VueWrapper): Promise<void> {
    await wrapper.find('[data-testid="conversation-menu"]').trigger('click');
}

describe('Messaging/Show', () => {
    beforeEach(() => {
        router.post.mockReset();
        notifications.success.mockReset();
        // happy-dom has no modal dialogs
        HTMLDialogElement.prototype.showModal = vi.fn();
        HTMLDialogElement.prototype.close = vi.fn();
    });

    it('offers «Bloquear a Ana» in a conversation between two the viewer may block', async () => {
        const wrapper = mountShow();
        await openMenu(wrapper);

        expect(wrapper.find('[data-testid="conversation-menu-block"]').text()).toBe(
            'Bloquear a Ana'
        );
        wrapper.unmount();
    });

    it('leaves it out when the server says the person cannot block', async () => {
        const wrapper = mountShow({ canBlock: false });
        await openMenu(wrapper);

        expect(wrapper.find('[data-testid="conversation-menu-block"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="conversation-menu-leave"]').exists()).toBe(true);
        wrapper.unmount();
    });

    it('blocks after confirming and tells the person', async () => {
        const wrapper = mountShow();
        await openMenu(wrapper);
        await wrapper.find('[data-testid="conversation-menu-block"]').trigger('click');

        const confirm = wrapper
            .findAll('dialog button')
            .find((button) => button.text() === 'Bloquear');
        expect(confirm).toBeDefined();
        await confirm?.trigger('click');

        const call = router.post.mock.lastCall as [string, unknown, VisitOptions] | undefined;
        expect(call?.[0]).toBe('/mensajes/c1/bloquear');
        expect(call?.[2].preserveScroll).toBe(true);

        call?.[2].onSuccess?.();
        expect(notifications.success).toHaveBeenCalledWith('Has bloqueado a Ana');
        wrapper.unmount();
    });
});
