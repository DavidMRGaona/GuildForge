<script setup lang="ts">
import { computed, onMounted, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { usePage } from '@inertiajs/vue3';
import { useAppStore } from '@/stores/useAppStore';
import { useFavicons } from '@/composables/useFavicons';
import { useNotifications } from '@/composables/useNotifications';
import type { FlashMessages } from '@/types';
import type { ThemeSettings } from '@/types/inertia';
import TheHeader from '@/components/layout/TheHeader.vue';
import TheFooter from '@/components/layout/TheFooter.vue';
import NotificationToast from '@/components/ui/NotificationToast.vue';
import ModuleSlot from '@/components/layout/ModuleSlot.vue';
import ImpersonationBanner from '@/components/layout/ImpersonationBanner.vue';
import VerificationBanner from '@/components/layout/VerificationBanner.vue';

const { t } = useI18n();
const page = usePage();
const appStore = useAppStore();

// Initialize dynamic favicon switching based on theme
useFavicons();

const theme = computed(() => page.props.theme as ThemeSettings | undefined);
// The font files come with app.css (resources/css/fonts.css, core#557): the variables pick the family
const cssVariables = computed(() => theme.value?.cssVariables ?? '');

// Initialize theme settings immediately (synchronously) so components can read them
// This ensures isThemeToggleVisible has the correct value on first render
appStore.setThemeSettings(theme.value);

onMounted(() => {
    appStore.initTheme(theme.value);
});

// A warning flashed by the server is shown on whatever page comes next: for instance how many
// recovery codes are left after signing in with one (core#770). It lasts longer than a notice
const notifications = useNotifications();
const WARNING_TIMEOUT = 12000;
watch(
    () => (page.props.flash as FlashMessages | undefined)?.warning,
    (warning) => {
        if (warning) {
            notifications.warning(warning, WARNING_TIMEOUT);
        }
    },
    { immediate: true }
);

// Watch for theme changes (e.g., after admin update)
watch(theme, (newTheme) => {
    if (newTheme) {
        appStore.setThemeSettings(newTheme);
        appStore.initTheme(newTheme);
    }
});
</script>

<template>
    <div class="flex min-h-screen flex-col bg-page transition-colors duration-200">
        <!-- Inject CSS Variables -->
        <component :is="'style'" v-if="cssVariables">{{ cssVariables }}</component>

        <a
            href="#main-content"
            class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded focus:bg-surface focus:px-4 focus:py-2 focus:text-primary focus:outline-none focus:ring-2 focus:ring-primary-500"
        >
            {{ t('a11y.skipToContent') }}
        </a>
        <ImpersonationBanner />
        <ModuleSlot name="before-header" />
        <TheHeader />
        <VerificationBanner />
        <ModuleSlot name="after-header" />
        <main id="main-content" class="flex-1">
            <ModuleSlot name="before-content" />
            <slot />
            <ModuleSlot name="after-content" />
        </main>
        <ModuleSlot name="before-footer" />
        <TheFooter />
        <ModuleSlot name="after-footer" />
        <NotificationToast />
    </div>
</template>
