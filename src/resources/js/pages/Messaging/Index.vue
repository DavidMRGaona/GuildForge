<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Mail, SquarePen } from '@lucide/vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import ConversationRow from '@/components/messaging/ConversationRow.vue';
import { usePagination } from '@/composables/usePagination';
import { useRoutes } from '@/composables/useRoutes';
import { buttonClasses } from '@/utils/buttonClasses';
import type { MessagingIndexPageProps } from '@/types/messaging';

/**
 * «Mensajes» (core#902): the person's conversations by last activity, with the «Sin leer» filter
 * (`?filtro=sin-leer`, kept by the pagination links) and «Nueva conversación» when they may open one.
 */
const props = defineProps<MessagingIndexPageProps>();

const { t } = useI18n();
const routes = useRoutes();

const {
    firstItemNumber,
    lastItemNumber,
    hasPagination,
    canGoPrev,
    canGoNext,
    isNavigating,
    handlePrev,
    handleNext,
} = usePagination(() => props.conversations);

const onlyUnread = computed(() => props.filter === 'unread');
const filterClass = (current: boolean): string =>
    current ? 'bg-muted text-base-primary' : 'text-base-secondary hover:text-base-primary';
</script>

<template>
    <div data-testid="page-band" class="page-band">
        <div
            class="mx-auto flex max-w-3xl flex-wrap items-end justify-between gap-4 px-4 py-6 sm:px-6 lg:px-8"
        >
            <div>
                <h1 class="text-3xl font-bold tracking-tight text-base-primary">
                    {{ t('messaging.title') }}
                </h1>
                <p class="mt-2 text-base text-base-secondary">{{ t('messaging.index.intro') }}</p>
            </div>
            <Link
                v-if="props.canStart"
                :href="routes.messages.create"
                :class="buttonClasses({ variant: 'primary', size: 'md' })"
                data-testid="messaging-new"
            >
                <SquarePen class="mr-2 h-4 w-4" aria-hidden="true" />
                {{ t('messaging.index.newConversation') }}
            </Link>
        </div>
    </div>

    <div class="mx-auto max-w-3xl px-4 py-8 sm:px-6 lg:px-8">
        <nav
            :aria-label="t('messaging.index.filterLabel')"
            class="mb-6 inline-flex rounded-lg border border-default bg-surface p-1"
            data-testid="messaging-filter"
        >
            <Link
                :href="routes.messages.index"
                :aria-current="onlyUnread ? undefined : 'page'"
                class="rounded-md px-3 py-1.5 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                :class="filterClass(!onlyUnread)"
            >
                {{ t('messaging.index.filterAll') }}
            </Link>
            <Link
                :href="routes.messages.unread"
                :aria-current="onlyUnread ? 'page' : undefined"
                class="rounded-md px-3 py-1.5 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                :class="filterClass(onlyUnread)"
            >
                {{ t('messaging.index.filterUnread') }}
            </Link>
        </nav>

        <ul
            v-if="props.conversations.data.length > 0"
            :aria-label="t('messaging.index.listLabel')"
            class="divide-y divide-[var(--color-border)] overflow-hidden rounded-lg border border-default bg-surface"
            data-testid="messaging-list"
        >
            <li v-for="conversation in props.conversations.data" :key="conversation.id">
                <ConversationRow :conversation="conversation" />
            </li>
        </ul>

        <div
            v-else
            class="rounded-lg border border-default bg-surface p-10 text-center"
            data-testid="messaging-empty"
        >
            <Mail class="mx-auto h-10 w-10 text-base-muted" aria-hidden="true" />
            <p class="mt-3 text-base font-medium text-base-primary">
                {{ onlyUnread ? t('messaging.index.emptyUnread') : t('messaging.index.empty') }}
            </p>
            <p class="mt-1 text-sm text-base-secondary">
                {{
                    onlyUnread
                        ? t('messaging.index.emptyUnreadHint')
                        : t('messaging.index.emptyHint')
                }}
            </p>
        </div>

        <div
            v-if="hasPagination"
            class="mt-8 flex flex-wrap items-center justify-between gap-4 border-t border-default pt-6"
        >
            <p class="text-sm text-base-secondary">
                {{ t('common.showing') }}
                <span class="font-medium">{{ firstItemNumber }}</span>
                -
                <span class="font-medium">{{ lastItemNumber }}</span>
                {{ t('common.of') }}
                <span class="font-medium">{{ props.conversations.meta.total }}</span>
            </p>
            <div class="flex gap-2">
                <BaseButton
                    variant="secondary"
                    :disabled="!canGoPrev"
                    :loading="isNavigating"
                    @click="handlePrev"
                >
                    {{ t('common.previous') }}
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    :disabled="!canGoNext"
                    :loading="isNavigating"
                    @click="handleNext"
                >
                    {{ t('common.next') }}
                </BaseButton>
            </div>
        </div>
    </div>
</template>
