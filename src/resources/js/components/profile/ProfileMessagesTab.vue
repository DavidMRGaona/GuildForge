<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import BlockedPeopleCard from '@/components/profile/BlockedPeopleCard.vue';
import MessagingWhoCanWriteCard from '@/components/profile/MessagingWhoCanWriteCard.vue';
import { useVerificationGate } from '@/composables/useVerificationGate';
import type { MessagingSettingsProps } from '@/types/messaging';

/**
 * The «Mensajes» tab of the account settings (core#903): who may write to the person and whom
 * they blocked. The page only draws it while the server sends the settings (never impersonating).
 */
interface Props {
    settings: MessagingSettingsProps;
}

defineProps<Props>();

const { t } = useI18n();
// The messaging routes are closed to accounts that must verify their email
const gate = useVerificationGate();
</script>

<template>
    <div class="space-y-6" data-testid="profile-messages-tab">
        <p v-if="gate.blocked.value" class="text-sm text-warning">
            {{ t('messaging.settings.verifyFirst') }}
            <a :href="gate.noticeUrl" class="font-medium underline">{{ gate.linkLabel.value }}</a>
        </p>

        <MessagingWhoCanWriteCard
            :who-can-write="settings.whoCanWrite"
            :site-open-to="settings.siteOpenTo"
            :locked="gate.blocked.value"
        />

        <BlockedPeopleCard :people="settings.blocked" :locked="gate.blocked.value" />
    </div>
</template>
