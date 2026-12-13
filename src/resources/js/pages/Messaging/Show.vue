<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ArrowLeft, Ban, Bell, BellOff, LogOut, UserPlus } from '@lucide/vue';
import ActionsMenu from '@/components/messaging/ActionsMenu.vue';
import AddPeopleDialog from '@/components/messaging/AddPeopleDialog.vue';
import BlockPersonDialog from '@/components/messaging/BlockPersonDialog.vue';
import ConversationThread from '@/components/messaging/ConversationThread.vue';
import PersonAvatar from '@/components/messaging/PersonAvatar.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import { useNotifications } from '@/composables/useNotifications';
import { useRoutes } from '@/composables/useRoutes';
import { peopleNames } from '@/utils/messagingNames';
import type { MessagingShowPageProps } from '@/types/messaging';

/**
 * One private conversation (core#902): its title or the others' names and avatars, the «⋯» of a
 * free conversation («Añadir personas», «Silenciar» (core#904), «Salir de la conversación» and,
 * between two, «Bloquear a …», core#903) and the whole thread below.
 * Opening it already marked read on the server everything it brought.
 */
const props = defineProps<MessagingShowPageProps>();

const { t, locale } = useI18n();
const routes = useRoutes();
const notifications = useNotifications();

const addingPeople = ref(false);
const confirmingLeave = ref(false);
const leaving = ref(false);
const confirmingBlock = ref(false);
const blocking = ref(false);
const muting = ref(false);

const names = computed(() =>
    peopleNames(
        props.conversation.others.map((person) => person.name),
        0,
        locale.value,
        t
    )
);
const heading = computed(() => props.conversation.title ?? names.value);
const shownAvatars = computed(() => props.conversation.others.slice(0, 3));
const roomLeft = computed(() => Math.max(0, props.roomLeft));

/** The only other person of a conversation between two, when the viewer may block them. */
const blockable = computed(() => {
    const others = props.conversation.others;

    return props.conversation.kind === 'free' && props.canBlock && others.length === 1
        ? (others[0] ?? null)
        : null;
});

type MenuKey = 'add' | 'mute' | 'block' | 'leave';
const menuItems = computed(() => {
    const items: { key: MenuKey; label: string; icon: typeof UserPlus; danger?: boolean }[] = [];
    // A module's conversation (core#905) only offers muting, when its category allows it
    if (props.conversation.kind !== 'free') {
        if (props.canMute) {
            items.push(
                props.muted
                    ? { key: 'mute', label: t('messaging.show.unmute'), icon: Bell }
                    : { key: 'mute', label: t('messaging.show.mute'), icon: BellOff }
            );
        }

        return items;
    }
    if (props.canAddPeople && roomLeft.value > 0) {
        items.push({ key: 'add', label: t('messaging.show.addPeople'), icon: UserPlus });
    }
    if (props.canMute) {
        items.push(
            props.muted
                ? { key: 'mute', label: t('messaging.show.unmute'), icon: Bell }
                : { key: 'mute', label: t('messaging.show.mute'), icon: BellOff }
        );
    }
    if (blockable.value) {
        items.push({
            key: 'block',
            label: t('messaging.show.block', { name: blockable.value.name }),
            icon: Ban,
            danger: true,
        });
    }
    items.push({ key: 'leave', label: t('messaging.show.leave'), icon: LogOut, danger: true });

    return items;
});

function onMenu(key: MenuKey): void {
    if (key === 'add') {
        addingPeople.value = true;
    } else if (key === 'mute') {
        toggleMute();
    } else if (key === 'block') {
        confirmingBlock.value = true;
    } else {
        confirmingLeave.value = true;
    }
}

/** Mutes or unmutes the conversation's notices, as the mail's footer does. */
function toggleMute(): void {
    if (muting.value) {
        return;
    }
    const url = routes.messages.mute(props.conversation.id);
    const done = props.muted ? t('messaging.show.unmuted') : t('messaging.show.muted');
    const options = {
        preserveScroll: true,
        onStart: () => {
            muting.value = true;
        },
        onSuccess: () => notifications.success(done),
        onError: () => notifications.error(t('messaging.show.error')),
        onFinish: () => {
            muting.value = false;
        },
    };
    if (props.muted) {
        router.delete(url, options);
    } else {
        router.post(url, {}, options);
    }
}

function leave(): void {
    if (leaving.value) {
        return;
    }
    router.post(
        routes.messages.leave(props.conversation.id),
        {},
        {
            onStart: () => {
                leaving.value = true;
            },
            onError: () => notifications.error(t('messaging.show.error')),
            onFinish: () => {
                leaving.value = false;
            },
        }
    );
}
</script>

<template>
    <div data-testid="page-band" class="page-band">
        <div class="mx-auto max-w-4xl px-4 py-5 sm:px-6 lg:px-8">
            <Link
                :href="routes.messages.index"
                class="inline-flex items-center gap-1 rounded-sm text-sm font-medium text-primary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                data-testid="messaging-back"
            >
                <ArrowLeft class="h-4 w-4" aria-hidden="true" />
                {{ t('messaging.show.back') }}
            </Link>
            <div class="mt-3 flex items-center gap-3">
                <span v-if="shownAvatars.length > 0" class="flex shrink-0 -space-x-2">
                    <PersonAvatar
                        v-for="(person, index) in shownAvatars"
                        :key="person.handle ?? index"
                        :person="person"
                        class="ring-2 ring-(--color-bg-surface)"
                    />
                </span>
                <div class="min-w-0 flex-1">
                    <h1
                        class="break-words text-2xl font-bold tracking-tight text-base-primary sm:text-3xl"
                    >
                        {{ heading }}
                    </h1>
                    <p
                        v-if="conversation.kind === 'context' && conversation.contextLabel"
                        class="mt-1 flex flex-wrap items-center gap-x-2 text-sm text-base-secondary"
                        data-testid="messaging-context"
                    >
                        <span>{{ conversation.contextLabel }}</span>
                        <a
                            v-if="conversation.contextUrl"
                            :href="conversation.contextUrl"
                            class="rounded-sm font-medium text-primary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                            data-testid="messaging-context-link"
                            >{{ t('messaging.show.openContext') }}</a
                        >
                    </p>
                    <p
                        v-else-if="conversation.title"
                        class="mt-1 truncate text-sm text-base-secondary"
                    >
                        {{ t('messaging.show.with', { names }) }}
                    </p>
                </div>
                <ActionsMenu
                    v-if="menuItems.length > 0"
                    :label="t('messaging.show.menu')"
                    :items="menuItems"
                    :busy="leaving || blocking"
                    test-id="conversation-menu"
                    @select="onMenu"
                />
            </div>
        </div>
    </div>

    <div class="mx-auto max-w-4xl px-4 py-6 sm:px-6 lg:px-8">
        <p
            v-if="conversation.closedReason"
            class="mb-4 rounded-md border border-default bg-surface px-4 py-3 text-sm text-base-secondary"
            role="status"
            data-testid="messaging-closed-reason"
        >
            {{ t('messaging.show.closedBecause', { reason: conversation.closedReason }) }}
        </p>
        <ConversationThread :handle="thread" />
    </div>

    <AddPeopleDialog
        v-if="conversation.kind === 'free' && canAddPeople"
        v-model="addingPeople"
        :conversation-id="conversation.id"
        :max="roomLeft"
    />
    <ConfirmDialog
        v-model="confirmingLeave"
        :title="t('messaging.show.leaveTitle')"
        :message="t('messaging.show.leaveMessage')"
        :confirm-label="t('messaging.show.leaveConfirm')"
        :cancel-label="t('messaging.show.cancel')"
        confirm-variant="danger"
        @confirm="leave"
    />
    <!-- Kept mounted while the block is sent: the answer takes the option away -->
    <BlockPersonDialog
        v-if="conversation.kind === 'free'"
        v-model="confirmingBlock"
        v-model:busy="blocking"
        :conversation-id="conversation.id"
        :name="blockable?.name ?? ''"
    />
</template>
