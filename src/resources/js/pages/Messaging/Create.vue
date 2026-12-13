<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ArrowLeft, Info } from '@lucide/vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import PeoplePicker from '@/components/messaging/PeoplePicker.vue';
import { useRoutes } from '@/composables/useRoutes';
import type { MessagingCreatePageProps, MessagingPerson } from '@/types/messaging';

/**
 * «Nueva conversación» (core#902): people chosen by public name (somebody already chosen with
 * `?para=<handle>`), an optional title and the first message. Without a public name, a notice with
 * the way to choose one; any other refusal, or no conversations left today, shows why and no form.
 */
const props = defineProps<MessagingCreatePageProps>();

const { t } = useI18n();
const routes = useRoutes();
const page = usePage();

const people = ref<MessagingPerson[]>(props.preselected ? [props.preselected] : []);
const form = useForm({ title: '', recipients: [] as string[], body: '' });

const showForm = computed(() => props.refusal === null && props.startsLeft > 0);
const titleLength = computed(() => [...form.title].length);
const bodyLength = computed(() => [...form.body].length);
const recipientsError = computed(
    () =>
        form.errors.recipients ??
        Object.entries(page.props.errors ?? {}).find(([key]) =>
            key.startsWith('recipients.')
        )?.[1] ??
        null
);
const canSubmit = computed(
    () =>
        people.value.length > 0 &&
        form.body.trim() !== '' &&
        bodyLength.value <= props.limits.body &&
        titleLength.value <= props.limits.title &&
        !form.processing
);

function submit(): void {
    if (!canSubmit.value) {
        return;
    }
    form.transform((data) => ({
        title: data.title.trim() === '' ? null : data.title,
        recipients: people.value.flatMap((person) =>
            person.handle === null ? [] : [person.handle]
        ),
        body: data.body,
    })).post(routes.messages.store);
}

function onBodyKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        submit();
    }
}
</script>

<template>
    <div data-testid="page-band" class="page-band">
        <div class="mx-auto max-w-3xl px-4 py-6 sm:px-6 lg:px-8">
            <Link
                :href="routes.messages.index"
                class="inline-flex items-center gap-1 rounded-sm text-sm font-medium text-primary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
            >
                <ArrowLeft class="h-4 w-4" aria-hidden="true" />
                {{ t('messaging.create.back') }}
            </Link>
            <h1 class="mt-3 text-3xl font-bold tracking-tight text-base-primary">
                {{ t('messaging.create.title') }}
            </h1>
            <p class="mt-2 text-base text-base-secondary">{{ t('messaging.create.intro') }}</p>
        </div>
    </div>

    <div class="mx-auto max-w-3xl px-4 py-8 sm:px-6 lg:px-8">
        <div
            v-if="refusal === 'no_public_name'"
            class="flex gap-3 rounded-lg border border-default bg-surface p-5"
            data-testid="messaging-no-public-name"
        >
            <Info class="mt-0.5 h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
            <div class="text-sm">
                <p class="text-base-primary">{{ t('messaging.create.noPublicName') }}</p>
                <Link
                    :href="routes.profile"
                    class="mt-2 inline-block font-medium text-primary hover:underline"
                >
                    {{ t('messaging.create.noPublicNameLink') }}
                </Link>
            </div>
        </div>

        <div
            v-else-if="refusal !== null || startsLeft <= 0"
            class="flex gap-3 rounded-lg border border-default bg-surface p-5"
            data-testid="messaging-refusal"
        >
            <Info class="mt-0.5 h-5 w-5 shrink-0 text-base-muted" aria-hidden="true" />
            <div class="text-sm">
                <p class="font-medium text-base-primary">{{ t('messaging.create.refused') }}</p>
                <p class="mt-1 text-base-secondary">
                    {{
                        refusal !== null
                            ? (refusalMessage ?? '')
                            : t('messaging.create.noStartsLeft')
                    }}
                </p>
            </div>
        </div>

        <form
            v-if="showForm"
            class="space-y-6 rounded-lg border border-default bg-surface p-4 sm:p-6"
            novalidate
            data-testid="messaging-create-form"
            @submit.prevent="submit"
        >
            <div>
                <p
                    id="messaging-recipients-label"
                    class="block text-sm font-medium text-base-primary"
                >
                    {{ t('messaging.create.recipients') }}
                </p>
                <p class="mb-2 text-xs text-base-muted">
                    {{ t('messaging.create.recipientsHint', { max: limits.people }) }}
                </p>
                <PeoplePicker
                    v-model="people"
                    :max="limits.people"
                    :error="recipientsError"
                    labelledby="messaging-recipients-label"
                    :autofocus="people.length === 0"
                />
            </div>

            <div>
                <label for="messaging-title" class="block text-sm font-medium text-base-primary">
                    {{ t('messaging.create.titleLabel') }}
                    <span class="font-normal text-base-muted">{{
                        t('messaging.create.titleOptional')
                    }}</span>
                </label>
                <input
                    id="messaging-title"
                    v-model="form.title"
                    type="text"
                    :aria-invalid="
                        form.errors.title || titleLength > limits.title ? 'true' : 'false'
                    "
                    aria-describedby="messaging-title-hint"
                    class="mt-1 block min-h-11 w-full rounded-md border border-default bg-surface px-3 text-sm text-base-primary focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500"
                />
                <p
                    id="messaging-title-hint"
                    class="mt-1 flex justify-between gap-3 text-xs text-base-muted"
                >
                    <span>{{ t('messaging.create.titleHint') }}</span>
                    <span :class="titleLength > limits.title ? 'font-semibold text-error' : ''">{{
                        t('messaging.thread.counter', { count: titleLength, max: limits.title })
                    }}</span>
                </p>
                <p v-if="form.errors.title" role="alert" class="mt-1 text-sm text-error">
                    {{ form.errors.title }}
                </p>
            </div>

            <div>
                <label for="messaging-body" class="block text-sm font-medium text-base-primary">
                    {{ t('messaging.create.bodyLabel') }}
                </label>
                <textarea
                    id="messaging-body"
                    v-model="form.body"
                    rows="6"
                    :aria-invalid="form.errors.body || bodyLength > limits.body ? 'true' : 'false'"
                    aria-describedby="messaging-body-hint"
                    class="mt-1 block w-full resize-y rounded-md border border-default bg-surface px-3 py-2 text-sm text-base-primary focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500"
                    @keydown="onBodyKeydown"
                />
                <p
                    id="messaging-body-hint"
                    class="mt-1 flex justify-between gap-3 text-xs text-base-muted"
                >
                    <span class="hidden sm:inline">{{ t('messaging.thread.composerHint') }}</span>
                    <span :class="bodyLength > limits.body ? 'font-semibold text-error' : ''">{{
                        t('messaging.thread.counter', { count: bodyLength, max: limits.body })
                    }}</span>
                </p>
                <p v-if="form.errors.body" role="alert" class="mt-1 text-sm text-error">
                    {{ form.errors.body }}
                </p>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <p v-if="startsLeft <= 2" class="text-xs text-base-muted">
                    {{ t('messaging.create.startsLeft', { count: startsLeft }, startsLeft) }}
                </p>
                <BaseButton
                    type="submit"
                    :disabled="!canSubmit"
                    :loading="form.processing"
                    class="ml-auto"
                >
                    {{ t('messaging.create.submit') }}
                </BaseButton>
            </div>
        </form>
    </div>
</template>
