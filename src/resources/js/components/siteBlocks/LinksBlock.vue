<script setup lang="ts">
import { inject } from 'vue';
import { useI18n } from 'vue-i18n';
import FooterMenuLink from '@/components/layout/FooterMenuLink.vue';
import { FOOTER_BLOCK_TITLE_ID } from '@/components/siteBlocks/footerBlockTitle';
import type { MenuItem } from '@/types/navigation';

/**
 * Footer block `core.links`: the links of one footer menu, already filtered for the person viewing
 * (core#697). Submenus are drawn flat: a footer has no dropdowns.
 */
defineProps<{
    items: MenuItem[];
}>();

const { t } = useI18n();

// Named after the block's title when it has one
const titleId = inject(FOOTER_BLOCK_TITLE_ID, null);
</script>

<template>
    <nav
        v-if="items.length > 0"
        :aria-labelledby="titleId ?? undefined"
        :aria-label="titleId ? undefined : t('layout.footerLinks')"
    >
        <ul class="space-y-2">
            <template v-for="item in items" :key="item.id">
                <li>
                    <FooterMenuLink :item="item" />
                </li>
                <li v-for="child in item.children" :key="child.id" class="ps-3">
                    <FooterMenuLink :item="child" />
                </li>
            </template>
        </ul>
    </nav>
</template>
