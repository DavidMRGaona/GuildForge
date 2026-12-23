<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseButton from '@/components/ui/BaseButton.vue';
import { useNotifications } from '@/composables/useNotifications';
import { useTwoFactorApi } from '@/composables/useTwoFactorApi';

interface Props {
    open: boolean;
    asksForCode: boolean;
    /** Told before asking: what the copy will leave out. */
    missingModules: string[];
    /** And which modules do not say what they keep. */
    undeclaredModules: string[];
}

const props = defineProps<Props>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    /** The request is registered; the page reloads what it shows. */
    requested: [];
}>();

const ENDPOINT = '/perfil/mis-datos';

const { t, locale } = useI18n();
const notifications = useNotifications();
// Same proof and same failures as the two-factor routes: errors per field, or a text
const { send } = useTwoFactorApi();
const id = useId();

const dialogRef = ref<HTMLDialogElement | null>(null);
const password = ref('');
const code = ref('');
const errors = ref<Record<string, string>>({});
const failure = ref<string | null>(null);
const processing = ref(false);
// Two-factor authentication turned on in another tab since the page loaded: the server asks for it
const codeAsked = ref(false);

const showsCode = computed(() => props.asksForCode || codeAsked.value);

function list(names: string[]): string {
    return new Intl.ListFormat(locale.value, { style: 'long', type: 'conjunction' }).format(names);
}

function reset(): void {
    password.value = '';
    code.value = '';
    errors.value = {};
    failure.value = null;
    codeAsked.value = false;
}

function focusField(): void {
    void nextTick(() => {
        const field =
            errors.value.code && !errors.value.current_password ? 'code' : 'current_password';
        dialogRef.value?.querySelector<HTMLElement>(`[name="${field}"]`)?.focus();
    });
}

function close(): void {
    if (!processing.value) {
        emit('update:open', false);
    }
}

watch(
    () => props.open,
    (isOpen) => {
        // Nothing typed stays in memory once it is closed
        reset();
        if (isOpen) {
            dialogRef.value?.showModal();
            focusField();
        } else {
            dialogRef.value?.close();
        }
    }
);

async function submit(): Promise<void> {
    if (processing.value) {
        return;
    }

    processing.value = true;
    errors.value = {};
    failure.value = null;
    const result = await send<undefined>('POST', ENDPOINT, {
        current_password: password.value,
        ...(showsCode.value ? { code: code.value } : {}),
    });
    processing.value = false;

    if (!result.ok) {
        errors.value = result.errors;
        failure.value = result.message;
        codeAsked.value = codeAsked.value || result.errors.code !== undefined;
        focusField();

        return;
    }

    notifications.success(t('auth.profile.dataExport.requested'));
    emit('update:open', false);
    emit('requested');
}

function onCancel(event: Event): void {
    event.preventDefault();
    close();
}

// The browser may close it on its own (a second Escape, Android's back gesture)
function onClose(): void {
    if (props.open) {
        emit('update:open', false);
    }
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
            :aria-describedby="`${id}-intro`"
            class="fixed inset-0 m-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto rounded-lg border-0 bg-transparent p-0 backdrop:bg-neutral-900/60"
            data-testid="data-export-dialog"
            @cancel="onCancel"
            @close="onClose"
            @click="onBackdropClick"
        >
            <form
                class="w-full space-y-4 rounded-lg bg-surface p-5 shadow-xl sm:p-6 dark:shadow-depth"
                @submit.prevent="submit"
            >
                <div>
                    <h3 :id="`${id}-title`" class="text-lg font-semibold text-base-primary">
                        {{ t('auth.profile.dataExport.dialog.title') }}
                    </h3>
                    <p :id="`${id}-intro`" class="mt-1 text-sm text-base-secondary">
                        {{
                            showsCode
                                ? t('auth.profile.dataExport.dialog.introWithCode')
                                : t('auth.profile.dataExport.dialog.intro')
                        }}
                    </p>
                </div>

                <p
                    v-if="missingModules.length > 0"
                    class="rounded-md bg-warning-light p-3 text-sm text-base-primary"
                    data-testid="data-export-missing"
                >
                    {{
                        t('auth.profile.dataExport.dialog.missing', {
                            modules: list(missingModules),
                        })
                    }}
                </p>

                <p
                    v-if="undeclaredModules.length > 0"
                    class="rounded-md bg-muted p-3 text-sm text-base-primary"
                    data-testid="data-export-undeclared"
                >
                    {{
                        t('auth.profile.dataExport.dialog.undeclared', {
                            modules: list(undeclaredModules),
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
                        name="current_password"
                        type="password"
                        required
                        autocomplete="current-password"
                        :class="inputClasses"
                        :aria-invalid="errors.current_password ? 'true' : undefined"
                        :aria-describedby="
                            errors.current_password ? `${id}-password-error` : undefined
                        "
                    />
                    <p
                        v-if="errors.current_password"
                        :id="`${id}-password-error`"
                        class="mt-1 text-sm text-error"
                    >
                        {{ errors.current_password }}
                    </p>
                </div>

                <div v-if="showsCode">
                    <label
                        :for="`${id}-code`"
                        class="block text-sm font-medium text-base-secondary"
                    >
                        {{ t('auth.profile.twoFactor.dialog.anyCodeLabel') }}
                    </label>
                    <input
                        :id="`${id}-code`"
                        v-model="code"
                        name="code"
                        type="text"
                        required
                        autocomplete="one-time-code"
                        maxlength="32"
                        :class="[inputClasses, 'font-mono tracking-widest']"
                        :aria-invalid="errors.code ? 'true' : undefined"
                        :aria-describedby="errors.code ? `${id}-code-error` : undefined"
                    />
                    <p v-if="errors.code" :id="`${id}-code-error`" class="mt-1 text-sm text-error">
                        {{ errors.code }}
                    </p>
                </div>

                <p
                    v-if="failure"
                    role="alert"
                    class="rounded-md bg-error-light p-3 text-sm text-error"
                >
                    {{ failure }}
                </p>

                <div class="flex flex-wrap justify-end gap-2 pt-1">
                    <BaseButton
                        type="button"
                        variant="secondary"
                        size="sm"
                        :disabled="processing"
                        @click="close"
                    >
                        {{ t('common.cancel') }}
                    </BaseButton>
                    <BaseButton type="submit" size="sm" :disabled="processing">
                        {{
                            processing
                                ? t('common.loading')
                                : t('auth.profile.dataExport.dialog.submit')
                        }}
                    </BaseButton>
                </div>
            </form>
        </dialog>
    </Teleport>
</template>
