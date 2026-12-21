import { computed, onScopeDispose, ref, watch } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useAuth } from '@/composables/useAuth';
import { useRoutes } from '@/composables/useRoutes';
import { useOnNavigate } from '@/composables/useOnNavigate';

export type VerificationLinkResendState = 'idle' | 'sent' | 'throttled' | 'error';

export interface VerificationLinkResend {
    state: Ref<VerificationLinkResendState>;
    /** Seconds until another link may be asked for; 0 when it may now. */
    secondsLeft: ComputedRef<number>;
    /** The wait as people read it («45 s», «12 min», «2 h 5 min»); empty when there is none. */
    waitLabel: ComputedRef<string>;
    /** True while the button must stay disabled: sending, or waiting for the next allowed link. */
    disabled: ComputedRef<boolean>;
    processing: ComputedRef<boolean>;
    resend: () => void;
}

const HTTP_TOO_MANY_REQUESTS = 429;
const SECOND_MS = 1000;
const MINUTE = 60;
const HOUR = 3600;

/**
 * «Reenviar enlace» of the verification banner and the notice page (core#1032).
 *
 * The server limits the links per account and shares how long to wait in
 * `auth.user.verificationLinkAvailableIn`; the button stays disabled with a countdown until then,
 * also after a reload. Every request reloads only `auth`, so the wait is always the server's
 * (after a link, and after a refusal), and the page never gets the resend flash: this shows its
 * own feedback. When the limits cannot be read the prop is null and the button stays enabled:
 * the server refuses on its own if it must.
 */
export function useVerificationLinkResend(): VerificationLinkResend {
    const { t } = useI18n();
    const routes = useRoutes();
    const { user } = useAuth();

    const form = useForm({});
    const state = ref<VerificationLinkResendState>('idle');
    const availableAt = ref<number>(0);
    const now = ref<number>(Date.now());
    let timer: ReturnType<typeof setInterval> | null = null;

    function stopTimer(): void {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    }

    function startTimer(): void {
        stopTimer();
        now.value = Date.now();

        if (availableAt.value <= now.value) {
            return;
        }

        timer = setInterval(() => {
            now.value = Date.now();

            if (now.value >= availableAt.value) {
                stopTimer();
            }
        }, SECOND_MS);
    }

    watch(
        () => user.value?.verificationLinkAvailableIn ?? null,
        (seconds) => {
            availableAt.value =
                typeof seconds === 'number' && seconds > 0 ? Date.now() + seconds * SECOND_MS : 0;
            startTimer();
        },
        { immediate: true }
    );

    onScopeDispose(stopTimer);

    // The feedback is about this page's resend, not the next page's
    useOnNavigate(() => {
        state.value = 'idle';
    });

    const secondsLeft = computed<number>(() =>
        Math.max(0, Math.ceil((availableAt.value - now.value) / SECOND_MS))
    );

    const waitLabel = computed<string>(() => {
        const seconds = secondsLeft.value;

        if (seconds <= 0) {
            return '';
        }

        if (seconds < MINUTE) {
            return t('auth.verificationWait.seconds', { n: seconds });
        }

        if (seconds < HOUR) {
            return t('auth.verificationWait.minutes', { n: Math.ceil(seconds / MINUTE) });
        }

        const totalMinutes = Math.ceil(seconds / MINUTE);
        const hours = Math.floor(totalMinutes / MINUTE);
        const minutes = totalMinutes % MINUTE;

        return minutes === 0
            ? t('auth.verificationWait.hours', { h: hours })
            : t('auth.verificationWait.hoursAndMinutes', { h: hours, m: minutes });
    });

    const processing = computed<boolean>(() => form.processing);
    const disabled = computed<boolean>(() => form.processing || secondsLeft.value > 0);

    function refreshWait(): void {
        router.reload({ only: ['auth'] });
    }

    function resend(): void {
        if (disabled.value) {
            return;
        }

        state.value = 'idle';

        form.post(routes.auth.resendVerification, {
            preserveScroll: true,
            preserveState: true,
            // Partial reload: the page does not get the resend flash and `auth` brings the new wait
            only: ['auth'],
            onSuccess: () => {
                state.value = 'sent';
            },
            onError: () => {
                state.value = 'error';
            },
            // Handled here instead of Inertia's error dialog
            onHttpException: (response) => {
                if (response.status === HTTP_TOO_MANY_REQUESTS) {
                    state.value = 'throttled';
                    refreshWait();
                } else {
                    state.value = 'error';
                }

                return false;
            },
            onNetworkError: () => {
                state.value = 'error';

                return false;
            },
        });
    }

    return { state, secondsLeft, waitLabel, disabled, processing, resend };
}
