<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { MailWarning } from '@lucide/vue';
import { useAuth } from '@/composables/useAuth';
import { useRoutes } from '@/composables/useRoutes';
import { useVerificationLinkResend } from '@/composables/useVerificationLinkResend';

const { t } = useI18n();
const page = usePage();
const routes = useRoutes();
const { user, isAuthenticated, isEmailVerified, mustVerifyEmail } = useAuth();

// Every unverified account (core#1032): some modules ask for a verified email even when the
// site does not require it. The notice page explains the same thing (and uses AuthLayout anyway)
const visible = computed<boolean>(
    () => isAuthenticated.value && !isEmailVerified.value && page.component !== 'Auth/VerifyEmail'
);

const email = computed<string>(() => user.value?.verificationEmail ?? user.value?.email ?? '');

const message = computed<string>(() =>
    mustVerifyEmail.value
        ? t('auth.verificationBanner.messageRequired', { email: email.value })
        : t('auth.verificationBanner.messageOptional', { email: email.value })
);

const { state, waitLabel, disabled, processing, resend } = useVerificationLinkResend();

const feedback = computed<string>(() => {
    switch (state.value) {
        case 'sent':
            return t('auth.verificationBanner.sent');
        case 'throttled':
            return t('auth.verificationBanner.throttled');
        case 'error':
            return t('auth.verificationBanner.error');
        default:
            return '';
    }
});

const buttonLabel = computed<string>(() => {
    if (processing.value) {
        return t('auth.verificationBanner.sending');
    }

    return waitLabel.value !== ''
        ? t('auth.verificationBanner.resendIn', { wait: waitLabel.value })
        : t('auth.verificationBanner.resend');
});
</script>

<template>
    <div
        v-if="visible"
        class="border-b border-warning bg-warning-light"
        :aria-label="t('auth.verificationBanner.label')"
        role="region"
    >
        <div
            class="mx-auto flex max-w-7xl flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4 sm:px-6 lg:px-8"
        >
            <div class="flex items-start gap-3" role="status">
                <MailWarning class="mt-0.5 h-5 w-5 shrink-0 text-warning" aria-hidden="true" />
                <div class="text-sm text-base-primary">
                    <p>{{ message }}</p>
                    <p v-if="feedback" class="mt-1 font-medium">{{ feedback }}</p>
                </div>
            </div>

            <div class="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-1 pl-8 sm:pl-0">
                <button
                    type="button"
                    class="min-h-[44px] text-sm font-semibold text-base-primary underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 disabled:no-underline disabled:opacity-70"
                    :class="processing ? 'disabled:cursor-wait' : 'disabled:cursor-not-allowed'"
                    :disabled="disabled"
                    data-testid="verification-resend"
                    @click="resend"
                >
                    {{ buttonLabel }}
                </button>
                <Link
                    :href="routes.auth.verifyEmail"
                    class="inline-flex min-h-[44px] items-center text-sm font-semibold text-base-primary underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                >
                    {{ t('auth.verificationBanner.moreInfo') }}
                </Link>
            </div>
        </div>
    </div>
</template>
