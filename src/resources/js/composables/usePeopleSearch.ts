import { computed, readonly, ref, watch } from 'vue';
import type { ComputedRef, DeepReadonly, Ref } from 'vue';
import { useRoutes } from '@/composables/useRoutes';
import { messagingRequest } from '@/utils/messagingApi';
import type { MessagingPerson } from '@/types/messaging';

/** Fewest characters the server searches with. */
export const PEOPLE_SEARCH_MIN_LENGTH = 2;

/** Wait after the last key before asking. */
export const PEOPLE_SEARCH_DELAY_MS = 250;

export interface UsePeopleSearchReturn {
    query: Ref<string>;
    results: Readonly<Ref<DeepReadonly<MessagingPerson[]>>>;
    searching: Readonly<Ref<boolean>>;
    /** A search answered (results may be empty). */
    searched: Readonly<Ref<boolean>>;
    failed: Readonly<Ref<boolean>>;
    /** Something typed, but fewer characters than the server searches with. */
    tooShort: ComputedRef<boolean>;
    /** Empty the box and forget the results (and any search on its way). */
    clear: () => void;
}

function isPerson(value: unknown): value is MessagingPerson {
    return (
        typeof value === 'object' &&
        value !== null &&
        'name' in value &&
        typeof value.name === 'string' &&
        'handle' in value &&
        (value.handle === null || typeof value.handle === 'string')
    );
}

function peopleOf(value: unknown): MessagingPerson[] {
    if (
        typeof value === 'object' &&
        value !== null &&
        'people' in value &&
        Array.isArray(value.people)
    ) {
        return value.people.filter(isPerson);
    }

    return [];
}

/**
 * The search of people to write to (core#902): asks `/mensajes/personas` 250 ms after the last key,
 * from two characters on; an older search answering late never replaces a newer one.
 */
export function usePeopleSearch(
    conversationId: () => string | null = () => null
): UsePeopleSearchReturn {
    const routes = useRoutes();
    const query = ref('');
    const results = ref<MessagingPerson[]>([]);
    const searching = ref(false);
    const searched = ref(false);
    const failed = ref(false);
    let timer: ReturnType<typeof setTimeout> | null = null;
    let asked = 0;

    const trimmed = computed(() => query.value.trim());
    const tooShort = computed(
        () => trimmed.value.length > 0 && [...trimmed.value].length < PEOPLE_SEARCH_MIN_LENGTH
    );

    function cancel(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
        asked++;
        searching.value = false;
    }

    async function search(text: string): Promise<void> {
        const ticket = ++asked;
        searching.value = true;
        const params = new URLSearchParams({ q: text });
        const conversation = conversationId();
        if (conversation !== null) {
            params.set('conversacion', conversation);
        }
        const answer = await messagingRequest<unknown>(
            `${routes.messages.people}?${params.toString()}`
        );
        if (ticket !== asked) {
            return;
        }
        searching.value = false;
        searched.value = true;
        failed.value = !answer.ok;
        results.value = answer.ok ? peopleOf(answer.data) : [];
    }

    watch(trimmed, (text) => {
        cancel();
        failed.value = false;
        searched.value = false;
        results.value = [];
        if ([...text].length < PEOPLE_SEARCH_MIN_LENGTH) {
            return;
        }
        timer = setTimeout(() => {
            timer = null;
            void search(text);
        }, PEOPLE_SEARCH_DELAY_MS);
    });

    function clear(): void {
        cancel();
        query.value = '';
        results.value = [];
        searched.value = false;
        failed.value = false;
    }

    return {
        query,
        results: readonly(results) as Readonly<Ref<DeepReadonly<MessagingPerson[]>>>,
        searching: readonly(searching),
        searched: readonly(searched),
        failed: readonly(failed),
        tooShort,
        clear,
    };
}
