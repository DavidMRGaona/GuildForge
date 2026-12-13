<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { X } from '@lucide/vue';
import PersonAvatar from '@/components/messaging/PersonAvatar.vue';
import { usePeopleSearch } from '@/composables/usePeopleSearch';
import type { MessagingPerson } from '@/types/messaging';

/**
 * Choosing people to write to by their public name (core#902): a combobox whose list shows what
 * the server finds (only people the person may write to; with `conversationId`, nobody already in
 * it) and the people chosen as chips that can be taken out. The forms send their handles.
 */
interface Props {
    /** How many may be chosen. */
    max: number;
    /** Leave out who is already in this conversation. */
    conversationId?: string | null;
    disabled?: boolean;
    /** The field's error, from the page. */
    error?: string | null;
    /** Accessible name of the search box (the page may show a visible label instead). */
    label?: string | undefined;
    /** Id of a visible label of the field. */
    labelledby?: string | undefined;
    autofocus?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    conversationId: null,
    disabled: false,
    error: null,
    label: undefined,
    labelledby: undefined,
    autofocus: false,
});

const chosen = defineModel<MessagingPerson[]>({ default: () => [] });

const { t } = useI18n();
const id = useId();
const listboxId = `${id}-listbox`;
const input = useTemplateRef<HTMLInputElement>('input');
const search = usePeopleSearch(() => props.conversationId);
const { query, results, searching, searched, failed, tooShort } = search;
const active = ref(-1);
const open = ref(false);

const full = computed(() => chosen.value.length >= props.max);
const chosenHandles = computed(() => new Set(chosen.value.map((person) => person.handle)));
const options = computed(() =>
    results.value.filter(
        (person) => person.handle !== null && !chosenHandles.value.has(person.handle)
    )
);
const expanded = computed(() => open.value && options.value.length > 0);
const activeId = computed(() =>
    expanded.value && active.value >= 0 ? `${id}-option-${active.value}` : undefined
);

watch(options, () => {
    active.value = -1;
    open.value = true;
});

function choose(person: MessagingPerson): void {
    if (full.value || person.handle === null || chosenHandles.value.has(person.handle)) {
        return;
    }
    chosen.value = [...chosen.value, person];
    search.clear();
    open.value = false;
    input.value?.focus();
}

function remove(person: MessagingPerson): void {
    chosen.value = chosen.value.filter((one) => one.handle !== person.handle);
    input.value?.focus();
}

function onKeydown(event: KeyboardEvent): void {
    const count = options.value.length;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        if (count === 0) {
            return;
        }
        event.preventDefault();
        open.value = true;
        const step = event.key === 'ArrowDown' ? 1 : -1;
        active.value =
            active.value === -1 && step === -1 ? count - 1 : (active.value + step + count) % count;
    } else if (event.key === 'Enter') {
        const person = expanded.value ? options.value[active.value] : undefined;
        // Enter never submits the form from the search box
        event.preventDefault();
        if (person) {
            choose(person);
        }
    } else if (event.key === 'Escape' && expanded.value) {
        event.preventDefault();
        event.stopPropagation();
        open.value = false;
    } else if (event.key === 'Backspace' && query.value === '' && chosen.value.length > 0) {
        chosen.value = chosen.value.slice(0, -1);
    }
}

onMounted(() => {
    if (props.autofocus) {
        input.value?.focus();
    }
});

onBeforeUnmount(() => search.clear());
</script>

<template>
    <div class="space-y-2" data-testid="people-picker">
        <ul
            v-if="chosen.length > 0"
            class="flex flex-wrap gap-2"
            :aria-label="t('messaging.people.chosen')"
        >
            <li
                v-for="person in chosen"
                :key="person.handle ?? person.name"
                class="inline-flex max-w-full items-center gap-1.5 rounded-full bg-primary-light py-0.5 pl-1 pr-0.5 text-sm text-primary"
                data-testid="people-chip"
            >
                <PersonAvatar :person="person" size="sm" />
                <span class="truncate">{{ person.name }}</span>
                <button
                    type="button"
                    class="inline-flex size-8 shrink-0 items-center justify-center rounded-full hover:bg-surface focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                    :aria-label="t('messaging.people.remove', { name: person.name })"
                    :disabled="disabled"
                    @click="remove(person)"
                >
                    <X class="h-4 w-4" aria-hidden="true" />
                </button>
            </li>
        </ul>

        <div class="relative">
            <input
                :id="`${id}-search`"
                ref="input"
                v-model="query"
                type="text"
                role="combobox"
                autocomplete="off"
                :aria-label="labelledby ? undefined : (label ?? t('messaging.people.label'))"
                :aria-labelledby="labelledby"
                aria-autocomplete="list"
                :aria-expanded="expanded ? 'true' : 'false'"
                :aria-controls="listboxId"
                :aria-activedescendant="activeId"
                :aria-describedby="`${id}-status${error ? ` ${id}-error` : ''}`"
                :aria-invalid="error ? 'true' : 'false'"
                :placeholder="
                    full ? t('messaging.people.full', { max }) : t('messaging.people.placeholder')
                "
                :disabled="disabled || full"
                class="block min-h-11 w-full rounded-md border border-default bg-surface px-3 text-sm text-base-primary placeholder:text-base-muted focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500 disabled:opacity-60"
                data-testid="people-search"
                @keydown="onKeydown"
                @focus="open = true"
                @blur="open = false"
            />
            <ul
                v-show="expanded"
                :id="listboxId"
                role="listbox"
                :aria-label="t('messaging.people.results')"
                class="absolute left-0 right-0 z-20 mt-1 max-h-72 overflow-y-auto rounded-md border border-default bg-surface py-1 shadow-lg"
            >
                <li
                    v-for="(person, index) in options"
                    :id="`${id}-option-${index}`"
                    :key="person.handle ?? index"
                    role="option"
                    :aria-selected="index === active ? 'true' : 'false'"
                    class="flex min-h-11 cursor-pointer items-center gap-2 px-3 py-1.5 text-sm text-base-primary"
                    :class="index === active ? 'bg-muted' : 'hover:bg-muted'"
                    data-testid="people-option"
                    @mousedown.prevent
                    @click="choose(person)"
                >
                    <PersonAvatar :person="person" size="sm" />
                    <span class="min-w-0 truncate">{{ person.name }}</span>
                </li>
            </ul>
        </div>

        <p
            :id="`${id}-status`"
            class="text-xs text-base-muted"
            aria-live="polite"
            data-testid="people-status"
        >
            <template v-if="searching">{{ t('messaging.people.searching') }}</template>
            <template v-else-if="failed">{{ t('messaging.people.failed') }}</template>
            <template v-else-if="tooShort">{{ t('messaging.people.tooShort') }}</template>
            <template v-else-if="searched && options.length === 0">{{
                t('messaging.people.none')
            }}</template>
            <template v-else-if="searched">{{
                t('messaging.people.found', { count: options.length }, options.length)
            }}</template>
        </p>

        <p
            v-if="error"
            :id="`${id}-error`"
            role="alert"
            class="text-sm text-red-700 dark:text-red-400"
            data-testid="people-error"
        >
            {{ error }}
        </p>
    </div>
</template>
