<script setup lang="ts">
import type { LegalPageProps } from '@/types/legal';

defineProps<LegalPageProps>();
</script>

<template>
    <section class="bg-muted py-12 sm:py-16">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <h1 class="text-3xl font-bold tracking-tight text-heading sm:text-4xl">
                {{ title }}
            </h1>
        </div>
    </section>

    <section class="py-12 sm:py-16">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <!-- Sanitized server-side via SanitizesHtml trait (HTMLPurifier), see LegalPageService -->
            <!-- On phones a wide table (the cookies') scrolls by itself instead of the whole page -->
            <!-- eslint-disable vue/no-v-html -->
            <div
                :lang="language ?? undefined"
                class="prose prose-stone dark:prose-invert max-w-none max-sm:[&_table]:block max-sm:[&_table]:overflow-x-auto max-sm:[&_td]:min-w-32"
                v-html="content"
            />
            <!-- eslint-enable vue/no-v-html -->
            <p v-if="lastUpdated" class="mt-8 text-sm text-muted">
                {{ $t('legal.last_updated') }}: {{ lastUpdated }}
            </p>
        </div>
    </section>
</template>
