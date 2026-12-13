<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { EyeOff } from '@lucide/vue';

/**
 * Private messages while impersonating (core#902): nothing of anybody's conversations is shown,
 * not even the impersonated account's (answered with a 403).
 */
const { t } = useI18n();
</script>

<template>
    <div
        class="mx-auto max-w-xl px-4 py-16 text-center sm:px-6 lg:px-8"
        data-testid="messaging-unavailable"
    >
        <EyeOff class="mx-auto h-10 w-10 text-base-muted" aria-hidden="true" />
        <h1 class="mt-4 text-2xl font-bold tracking-tight text-base-primary">
            {{ t('messaging.unavailable.title') }}
        </h1>
        <p class="mt-2 text-base text-base-secondary">{{ t('messaging.unavailable.body') }}</p>
    </div>
</template>
