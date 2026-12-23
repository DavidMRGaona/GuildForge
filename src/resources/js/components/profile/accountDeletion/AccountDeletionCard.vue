<script setup lang="ts">
import { UserX } from '@lucide/vue';
import { Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AccountDeletionDialog from '@/components/profile/accountDeletion/AccountDeletionDialog.vue';
import HelpLink from '@/components/knowledge/HelpLink.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import BaseCard from '@/components/ui/BaseCard.vue';
import { useVerificationGate } from '@/composables/useVerificationGate';

/** «Darme de baja» (core#1057). */
interface Props {
    /** The account's second factor is on, so a code is asked for. */
    twoFactorActive: boolean;
}

defineProps<Props>();

const { t } = useI18n();
const page = usePage();
// Its routes are closed to accounts that must verify their email
const gate = useVerificationGate();
const dialogOpen = ref(false);

const impersonating = computed(() => (page.props.impersonation ?? null) !== null);
const blockedId = 'account-deletion-blocked';
const blocked = computed(() => impersonating.value || gate.blocked.value);
</script>

<template>
    <BaseCard>
        <template #header>
            <div class="flex items-center gap-3">
                <div
                    class="flex h-10 w-10 items-center justify-center rounded-lg bg-error-light text-error"
                >
                    <UserX class="h-5 w-5" aria-hidden="true" />
                </div>
                <div class="min-w-0 flex-1">
                    <h3 class="text-lg font-semibold text-base-primary">
                        {{ t('auth.profile.deletion.title') }}
                    </h3>
                </div>
                <HelpLink guide="core.site.delete-account" />
            </div>
        </template>

        <div class="space-y-4" data-testid="account-deletion-card">
            <p class="text-sm text-base-secondary">
                {{ t('auth.profile.deletion.intro') }}
            </p>

            <p
                v-if="blocked"
                :id="blockedId"
                class="rounded-md bg-warning-light p-3 text-sm text-base-primary"
            >
                <template v-if="impersonating">
                    {{ t('auth.profile.deletion.impersonating') }}
                </template>
                <template v-else>
                    {{ gate.reason('form') }}
                    <Link
                        :href="gate.noticeUrl"
                        class="font-semibold underline underline-offset-2 hover:no-underline"
                    >
                        {{ gate.linkLabel.value }}
                        <span aria-hidden="true">→</span>
                    </Link>
                </template>
            </p>

            <div class="flex justify-end">
                <BaseButton
                    type="button"
                    variant="danger"
                    :disabled="blocked"
                    :aria-describedby="blocked ? blockedId : undefined"
                    @click="dialogOpen = true"
                >
                    {{ t('auth.profile.deletion.open') }}
                </BaseButton>
            </div>
        </div>

        <AccountDeletionDialog v-model:open="dialogOpen" :two-factor-active="twoFactorActive" />
    </BaseCard>
</template>
