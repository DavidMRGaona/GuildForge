<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import FormCheckbox from '@/components/form/FormCheckbox.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import { useAuth } from '@/composables/useAuth';
import { useRoutes } from '@/composables/useRoutes';
import { useTwoFactorApi } from '@/composables/useTwoFactorApi';
import type { AccountDeletionPreview, AccountDeletionResult } from '@/types/accountDeletion';
import { VENUE_TIMEZONE } from '@/utils/datetime';
import { forgetThisDevice } from '@/utils/webPush';

/**
 * What deleting the account means, asked for each time it opens, and then the password, the code and
 * the box. Once it is done the session no longer exists: the dialog stays to say until when it can be
 * undone, and leaving it loads the home page anew.
 */
interface Props {
    open: boolean;
    twoFactorActive: boolean;
}

const props = defineProps<Props>();

const emit = defineEmits<{ 'update:open': [value: boolean] }>();

type Step = 'loading' | 'refused' | 'form' | 'done';

const ENDPOINT = '/perfil/baja';
/** Asked only when the dialog opens: it runs the erasure and rolls it back. */
const PREVIEW_ENDPOINT = '/perfil/baja/previa';

const { t, locale } = useI18n();
const page = usePage();
const { user } = useAuth();
const routes = useRoutes();
const { send } = useTwoFactorApi();
const id = useId();

const dialogRef = ref<HTMLDialogElement | null>(null);
const step = ref<Step>('loading');
const preview = ref<AccountDeletionPreview | null>(null);
const dueAt = ref('');
const mailed = ref(true);
const password = ref('');
const code = ref('');
const confirmed = ref(false);
const errors = ref<Record<string, string>>({});
const failure = ref<string | null>(null);
const processing = ref(false);
/** Two-factor may have been turned on in another tab since the page loaded: the server says so. */
const codeWanted = ref(false);
const asksCode = computed(() => props.twoFactorActive || codeWanted.value);
/** Each opening asks again: an answer that comes after closing is not for the next one. */
let opening = 0;

const text = computed(() =>
    step.value === 'done' && !mailed.value ? 'doneWithoutMail' : step.value
);

const deadline = computed(() =>
    dueAt.value === ''
        ? ''
        : new Intl.DateTimeFormat(locale.value, {
              dateStyle: 'long',
              timeStyle: 'short',
              timeZone: VENUE_TIMEZONE,
          }).format(new Date(dueAt.value))
);

function dayLabel(day: string): string {
    // A calendar day has no time zone of its own
    return new Intl.DateTimeFormat(locale.value, { dateStyle: 'long', timeZone: 'UTC' }).format(
        new Date(`${day}T00:00:00Z`)
    );
}

function reset(): void {
    step.value = 'loading';
    preview.value = null;
    dueAt.value = '';
    mailed.value = true;
    password.value = '';
    code.value = '';
    confirmed.value = false;
    errors.value = {};
    failure.value = null;
    processing.value = false;
}

function focusFirst(): void {
    void nextTick(() => {
        dialogRef.value?.querySelector<HTMLElement>('[data-autofocus]')?.focus();
    });
}

/** The first field with an error, wherever it is; without one, the first field. */
function focusError(): void {
    void nextTick(() => {
        const invalid = dialogRef.value?.querySelector<HTMLElement>('[aria-invalid="true"]');
        if (invalid) {
            invalid.focus();
        } else {
            focusFirst();
        }
    });
}

async function load(): Promise<void> {
    const current = ++opening;
    const result = await send<AccountDeletionPreview>('POST', PREVIEW_ENDPOINT);

    if (current !== opening || !props.open) {
        return;
    }

    if (!result.ok) {
        // Nothing to say when it was already shown elsewhere: closing is all that is left
        if (result.message === null) {
            emit('update:open', false);

            return;
        }
        failure.value = result.message;
        step.value = 'refused';
    } else {
        preview.value = result.data;
        dueAt.value = result.data.dueAt;
        step.value = 'form';
    }

    focusFirst();
}

watch(
    () => props.open,
    (isOpen) => {
        reset();
        if (isOpen) {
            dialogRef.value?.showModal();
            void load();
        } else {
            opening++;
            dialogRef.value?.close();
        }
    }
);

function leave(): void {
    // A whole new page: nothing of the account stays in this one
    window.location.assign(routes.home);
}

function close(): void {
    if (processing.value) {
        return;
    }

    if (step.value === 'done') {
        leave();

        return;
    }

    emit('update:open', false);
}

async function submit(): Promise<void> {
    if (processing.value || step.value !== 'form') {
        return;
    }

    processing.value = true;
    errors.value = {};
    failure.value = null;
    const userId = user.value?.id ?? null;
    const result = await send<AccountDeletionResult>(
        'POST',
        ENDPOINT,
        {
            current_password: password.value,
            confirmation: confirmed.value,
            ...(asksCode.value ? { code: code.value } : {}),
        },
        t('auth.profile.deletion.dialog.uncertain')
    );
    processing.value = false;

    if (!result.ok) {
        errors.value = result.errors;
        codeWanted.value ||= Boolean(result.errors.code);
        failure.value = result.message;
        focusError();

        return;
    }

    password.value = '';
    code.value = '';
    dueAt.value = result.data.dueAt;
    mailed.value = result.data.mailed;
    step.value = 'done';
    focusFirst();

    // The server forgot this browser's push subscription; the browser drops its own
    if (page.props.webPush && userId !== null) {
        void forgetThisDevice(userId).catch(() => undefined);
    }
}

/** Escape, and Chromium's or Android's own ways of closing it, which skip `cancel`. */
function onCancel(event: Event): void {
    event.preventDefault();
    close();
}

function onClose(): void {
    if (!props.open) {
        return;
    }

    if (processing.value) {
        dialogRef.value?.showModal();

        return;
    }

    close();
}

function onBackdropClick(event: MouseEvent): void {
    if (event.target === dialogRef.value) {
        close();
    }
}

const inputClasses =
    'mt-1 block w-full rounded-md border border-default bg-surface px-3 py-2 text-base-primary focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500';
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialogRef"
            :aria-labelledby="`${id}-title`"
            :aria-describedby="`${id}-description`"
            class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto rounded-lg border-0 bg-transparent p-0 backdrop:bg-neutral-900/60"
            data-testid="account-deletion-dialog"
            @cancel="onCancel"
            @close="onClose"
            @click="onBackdropClick"
        >
            <form
                class="w-full space-y-4 rounded-lg bg-surface p-5 shadow-xl sm:p-6 dark:shadow-depth"
                :aria-busy="step === 'loading' || processing"
                @submit.prevent="submit"
            >
                <div>
                    <h3
                        :id="`${id}-title`"
                        tabindex="-1"
                        :data-autofocus="step === 'refused' || step === 'done' ? '' : undefined"
                        class="text-lg font-semibold text-base-primary focus:outline-none"
                    >
                        {{ t(`auth.profile.deletion.dialog.title.${step}`) }}
                    </h3>
                    <p
                        :id="`${id}-description`"
                        class="mt-1 text-sm text-base-secondary"
                        :role="step === 'refused' ? 'alert' : undefined"
                        data-testid="account-deletion-text"
                    >
                        <template v-if="step === 'refused'">{{ failure }}</template>
                        <template v-else>
                            {{ t(`auth.profile.deletion.dialog.text.${text}`, { date: deadline }) }}
                        </template>
                    </p>
                </div>

                <template v-if="step === 'form' && preview">
                    <p
                        v-if="preview.associationMember"
                        class="rounded-md bg-info-light p-3 text-sm text-base-primary"
                        data-testid="account-deletion-member"
                    >
                        {{ t('auth.profile.deletion.dialog.member') }}
                    </p>

                    <p class="text-sm text-base-secondary">
                        {{ t('auth.profile.deletion.dialog.published') }}
                    </p>

                    <p
                        class="text-sm text-base-secondary"
                        data-testid="account-deletion-activities"
                    >
                        {{ t('auth.profile.deletion.dialog.activities') }}
                    </p>

                    <p class="text-sm text-base-secondary" data-testid="account-deletion-copy">
                        {{ t('auth.profile.deletion.dialog.copy') }}
                    </p>

                    <section
                        v-if="preview.retained.length > 0"
                        class="rounded-md border border-default p-3 text-sm"
                        data-testid="account-deletion-retained"
                    >
                        <h4 class="font-semibold text-base-primary">
                            {{ t('auth.profile.deletion.dialog.retained') }}
                        </h4>
                        <ul class="mt-2 space-y-2">
                            <li v-for="item in preview.retained" :key="item.label">
                                <p class="break-words font-medium text-base-primary">
                                    {{ item.label }}
                                </p>
                                <p v-if="item.restErased" class="text-base-secondary">
                                    {{ t('auth.profile.deletion.dialog.onlyAPart') }}
                                </p>
                                <p v-if="item.reason" class="break-words text-base-secondary">
                                    {{ item.reason }}
                                </p>
                                <!-- Not always when it goes: the reason above says what the date is -->
                                <p class="text-base-secondary">
                                    {{
                                        item.until
                                            ? t(
                                                  item.atLeast
                                                      ? 'auth.profile.deletion.dialog.atLeastDate'
                                                      : 'auth.profile.deletion.dialog.date',
                                                  { date: dayLabel(item.until) }
                                              )
                                            : t('auth.profile.deletion.dialog.withoutEnd')
                                    }}
                                </p>
                            </li>
                        </ul>
                    </section>

                    <p
                        v-if="preview.inactiveModules.length > 0"
                        class="rounded-md bg-warning-light p-3 text-sm text-base-primary"
                        data-testid="account-deletion-modules"
                    >
                        {{
                            t('auth.profile.deletion.dialog.inactiveModules', {
                                modules: preview.inactiveModules.join(', '),
                            })
                        }}
                    </p>

                    <p
                        v-if="preview.uninstalledModules.length > 0"
                        class="rounded-md bg-warning-light p-3 text-sm text-base-primary"
                        data-testid="account-deletion-uninstalled-modules"
                    >
                        {{
                            t('auth.profile.deletion.dialog.uninstalledModules', {
                                modules: preview.uninstalledModules.join(', '),
                            })
                        }}
                    </p>

                    <p
                        v-if="preview.undeclaredModules.length > 0"
                        class="rounded-md bg-warning-light p-3 text-sm text-base-primary"
                        data-testid="account-deletion-undeclared-modules"
                    >
                        {{
                            t('auth.profile.deletion.dialog.undeclaredModules', {
                                modules: preview.undeclaredModules.join(', '),
                            })
                        }}
                    </p>

                    <div>
                        <label
                            :for="`${id}-password`"
                            class="block text-sm font-medium text-base-secondary"
                        >
                            {{ t('auth.profile.currentPassword') }}
                        </label>
                        <input
                            :id="`${id}-password`"
                            v-model="password"
                            type="password"
                            required
                            autocomplete="current-password"
                            data-autofocus
                            :class="inputClasses"
                            :aria-invalid="errors.current_password ? 'true' : undefined"
                            :aria-describedby="
                                errors.current_password ? `${id}-password-error` : undefined
                            "
                        />
                        <p
                            v-if="errors.current_password"
                            :id="`${id}-password-error`"
                            role="alert"
                            class="mt-1 text-sm text-error"
                        >
                            {{ errors.current_password }}
                        </p>
                    </div>

                    <div v-if="asksCode">
                        <label
                            :for="`${id}-code`"
                            class="block text-sm font-medium text-base-secondary"
                        >
                            {{ t('auth.profile.twoFactor.dialog.anyCodeLabel') }}
                        </label>
                        <input
                            :id="`${id}-code`"
                            v-model="code"
                            type="text"
                            required
                            autocomplete="one-time-code"
                            maxlength="32"
                            :class="[inputClasses, 'font-mono tracking-widest']"
                            :aria-invalid="errors.code ? 'true' : undefined"
                            :aria-describedby="errors.code ? `${id}-code-error` : undefined"
                        />
                        <p
                            v-if="errors.code"
                            :id="`${id}-code-error`"
                            role="alert"
                            class="mt-1 text-sm text-error"
                        >
                            {{ errors.code }}
                        </p>
                    </div>

                    <div>
                        <FormCheckbox
                            :id="`${id}-confirmation`"
                            v-model="confirmed"
                            :label="t('auth.profile.deletion.dialog.confirmation')"
                            :invalid="Boolean(errors.confirmation)"
                            :describedby="errors.confirmation ? `${id}-confirmation-error` : ''"
                        />
                        <p
                            v-if="errors.confirmation"
                            :id="`${id}-confirmation-error`"
                            role="alert"
                            class="mt-1 text-sm text-error"
                        >
                            {{ errors.confirmation }}
                        </p>
                    </div>

                    <p v-if="failure" role="alert" class="text-sm text-error">{{ failure }}</p>
                </template>

                <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <BaseButton
                        type="button"
                        :variant="step === 'done' ? 'primary' : 'secondary'"
                        :disabled="processing"
                        @click="close"
                    >
                        {{ t(`auth.profile.deletion.dialog.close.${step}`) }}
                    </BaseButton>
                    <BaseButton
                        v-if="step === 'form'"
                        type="submit"
                        variant="danger"
                        :disabled="processing || !confirmed"
                    >
                        {{
                            processing
                                ? t('common.loading')
                                : t('auth.profile.deletion.dialog.submit')
                        }}
                    </BaseButton>
                </div>
            </form>
        </dialog>
    </Teleport>
</template>
