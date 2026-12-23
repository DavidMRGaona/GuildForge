<script setup lang="ts">
import { Download } from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import BaseCard from '@/components/ui/BaseCard.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import HelpLink from '@/components/knowledge/HelpLink.vue';
import DataExportDialog from '@/components/profile/dataExport/DataExportDialog.vue';
import { useVerificationGate } from '@/composables/useVerificationGate';
import { VENUE_TIMEZONE } from '@/utils/datetime';
import type { DataExportProps } from '@/types/dataExport';

interface Props {
    dataExport: DataExportProps;
    /** With two-factor authentication on, asking for a copy takes a code too. */
    asksForCode: boolean;
}

const props = defineProps<Props>();

const { t, locale } = useI18n();
const gate = useVerificationGate();

const dialogOpen = ref(false);
const statusRef = ref<HTMLElement | null>(null);

function dateTime(iso: string | null): string {
    return iso === null
        ? ''
        : new Date(iso).toLocaleString(locale.value, {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
              timeZone: VENUE_TIMEZONE,
          });
}

function list(names: string[]): string {
    return new Intl.ListFormat(locale.value, { style: 'long', type: 'conjunction' }).format(names);
}

const copy = computed(() => props.dataExport.copy);
const canRequest = computed(() => props.dataExport.availableAt === null);

const status = computed((): string | null => {
    if (props.dataExport.fileGone) {
        return t('auth.profile.dataExport.fileGone');
    }

    switch (props.dataExport.status) {
        case 'pending':
            return t('auth.profile.dataExport.pending', {
                date: dateTime(props.dataExport.requestedAt),
            });
        case 'failed':
            return t('auth.profile.dataExport.failed');
        case 'withdrawn':
            return t('auth.profile.dataExport.withdrawn');
        default:
            return null;
    }
});
const isProblem = computed(() => props.dataExport.fileGone || props.dataExport.status === 'failed');

function onRequested(): void {
    // The answer carries no state: the page asks for it again, and the focus goes to what it says now
    router.reload({
        only: ['dataExport'],
        onFinish: () => {
            void nextTick(() => statusRef.value?.focus());
        },
    });
}
</script>

<template>
    <BaseCard>
        <template #header>
            <div class="flex items-center gap-3">
                <div
                    class="flex h-10 w-10 items-center justify-center rounded-lg bg-primary-100 text-primary dark:bg-primary-900/30"
                >
                    <Download class="h-5 w-5" aria-hidden="true" />
                </div>
                <div class="min-w-0 flex-1">
                    <h3 class="text-lg font-semibold text-base-primary">
                        {{ t('auth.profile.dataExport.title') }}
                    </h3>
                </div>
                <HelpLink guide="core.site.download-my-data" />
            </div>
        </template>

        <div class="space-y-4" data-testid="data-export-card">
            <p class="text-sm text-base-secondary">
                {{ t('auth.profile.dataExport.intro') }}
            </p>

            <p
                v-if="gate.blocked.value"
                id="data-export-verification-required"
                class="rounded-md bg-warning-light p-3 text-sm text-base-primary"
            >
                {{ gate.reason('form') }}
                <Link
                    :href="gate.noticeUrl"
                    class="font-semibold underline underline-offset-2 hover:no-underline"
                >
                    {{ gate.linkLabel.value }}
                    <span aria-hidden="true">→</span>
                </Link>
            </p>

            <p
                v-if="status !== null"
                ref="statusRef"
                tabindex="-1"
                role="status"
                class="rounded-md p-3 text-sm text-base-primary focus:outline-none"
                :class="isProblem ? 'bg-warning-light' : 'bg-muted'"
                data-testid="data-export-status"
            >
                {{ status }}
            </p>

            <div v-if="copy !== null" class="space-y-2" data-testid="data-export-copy">
                <p class="text-sm font-medium text-base-primary">
                    {{
                        t('auth.profile.dataExport.ready', {
                            date: dateTime(copy.readyAt),
                        })
                    }}
                </p>
                <p class="text-sm text-base-secondary">
                    {{ t('auth.profile.dataExport.until', { date: dateTime(copy.expiresAt) }) }}
                </p>
                <p v-if="copy.missingModules.length > 0" class="text-sm text-base-secondary">
                    {{
                        t('auth.profile.dataExport.leavesOut', {
                            modules: list(copy.missingModules),
                        })
                    }}
                </p>
                <p v-if="copy.undeclaredModules.length > 0" class="text-sm text-base-secondary">
                    {{
                        t('auth.profile.dataExport.mayLack', {
                            modules: list(copy.undeclaredModules),
                        })
                    }}
                </p>
                <!-- A file, never an Inertia visit -->
                <a
                    :href="copy.url"
                    class="inline-flex items-center gap-2 text-sm font-semibold text-primary underline underline-offset-2 hover:no-underline"
                    data-testid="data-export-download"
                >
                    <Download class="h-4 w-4" aria-hidden="true" />
                    {{ t('auth.profile.dataExport.download') }}
                </a>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-2">
                <p
                    v-if="!canRequest"
                    id="data-export-available-at"
                    class="min-w-0 flex-1 basis-48 text-sm text-base-muted"
                >
                    {{
                        t('auth.profile.dataExport.availableAt', {
                            date: dateTime(dataExport.availableAt),
                        })
                    }}
                </p>
                <BaseButton
                    type="button"
                    :variant="copy === null ? 'primary' : 'secondary'"
                    :disabled="!canRequest || gate.blocked.value"
                    :aria-describedby="
                        gate.blocked.value
                            ? 'data-export-verification-required'
                            : canRequest
                              ? undefined
                              : 'data-export-available-at'
                    "
                    @click="dialogOpen = true"
                >
                    {{
                        copy === null
                            ? t('auth.profile.dataExport.request')
                            : t('auth.profile.dataExport.requestAnother')
                    }}
                </BaseButton>
            </div>
        </div>

        <DataExportDialog
            v-model:open="dialogOpen"
            :asks-for-code="asksForCode"
            :missing-modules="dataExport.missingModules"
            :undeclared-modules="dataExport.undeclaredModules"
            @requested="onRequested"
        />
    </BaseCard>
</template>
