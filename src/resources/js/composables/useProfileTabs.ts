import { ref, computed, watch, type Ref, type ComputedRef } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useModuleSlots } from './useModuleSlots';
import type { ProfileTab, ProfileTabIcon } from '@/types/profile';
import type { ProfileTabMeta, SlotRegistration } from '@/types/slots';

interface UseProfileTabsReturn {
    tabs: ComputedRef<ProfileTab[]>;
    activeTabId: Ref<string>;
    activeTab: ComputedRef<ProfileTab | undefined>;
    setActiveTab: (id: string) => void;
    isActiveTab: (id: string) => boolean;
    /** The mail tab's preferences could not be fetched (network or server error). */
    mailPreferencesFailed: Ref<boolean>;
    /** Fetches the mail tab's preferences and shows the tab (also used to retry). */
    loadMailPreferences: () => void;
}

const DEFAULT_TAB = 'account';

/** Core tab with the personal calendar subscription, shown when the page says it is available. */
export const CALENDAR_TAB = 'calendar';

/**
 * Core tab where each person chooses which optional mail they receive. Every account has it;
 * `/perfil?tab=mail` is the address other pages and mails link to.
 */
export const MAIL_TAB = 'mail';

/**
 * Core tab with the password and two-factor authentication (core#769). Every account has it;
 * `/perfil?tab=seguridad` is the address mails and notices link to.
 */
export const SECURITY_TAB = 'seguridad';

/**
 * Core tab of private messages (core#903): «Quién puede escribirme» and the people blocked. Shown
 * while the page sends `messagingSettings` (null while impersonating).
 */
export const MESSAGES_TAB = 'mensajes';

/** Core tab with the person's proposals of events and articles; shown when they may propose or have any. */
export const PROPOSALS_TAB = 'proposals';

function tabFromUrl(url: string): string | null {
    return new URL(url, 'http://localhost').searchParams.get('tab');
}

function urlWithTab(url: string, id: string): string {
    const target = new URL(url, 'http://localhost');
    if (id === DEFAULT_TAB) {
        target.searchParams.delete('tab');
    } else {
        target.searchParams.set('tab', id);
    }
    return `${target.pathname}${target.search}${target.hash}`;
}

// A module hides its tab per request by sharing `false` under `visibleKey`
function isTabVisible(meta: ProfileTabMeta, props: Record<string, unknown>): boolean {
    return meta.visibleKey === undefined || props[meta.visibleKey] !== false;
}

export function useProfileTabs(): UseProfileTabsReturn {
    const { t } = useI18n();
    const { getSlotComponents, moduleSlots } = useModuleSlots();

    const page = usePage();

    // The active tab lives in the URL (`/perfil?tab=…`), so going back to the profile or a link
    // from a module page opens the same tab. The registrations arrive with the page (the tab
    // components may still be loading): a tab no module registers falls back to the account tab
    // Unresolved components are not in getSlotComponents yet, so read the registrations and
    // look the visibility prop up the same way the slot does: static props, then page props
    function registeredTabId(registration: SlotRegistration): string {
        return registration.profileTab?.tabId ?? registration.module;
    }

    function isRegistrationVisible(registration: SlotRegistration): boolean {
        if (!registration.profileTab) {
            return false;
        }
        const props: Record<string, unknown> = { ...registration.props };
        for (const key of registration.dataKeys) {
            if (key in page.props) {
                props[key] = page.props[key];
            }
        }
        return isTabVisible(registration.profileTab, props);
    }

    const profileRegistrations = computed(() =>
        (moduleSlots.value['profile-sections'] ?? []).filter(
            (registration) => registration.profileTab
        )
    );
    const hasCalendarTab = computed(() => {
        const feed = page.props.calendarFeed as { available?: unknown } | undefined;

        return feed?.available === true;
    });
    const hasMessagesTab = computed(
        () => page.props.messagingSettings !== null && page.props.messagingSettings !== undefined
    );
    const hasProposalsTab = computed(() => {
        const proposals = page.props.proposals as { available?: unknown } | undefined;

        return proposals?.available === true;
    });
    // During maintenance mode, someone let in only to turn two-factor on (core#772) gets
    // «Seguridad» alone: the server sends no other tab's data
    const securityOnly = page.props.securityOnly === true;
    const visibleTabIds = [
        SECURITY_TAB,
        ...(hasCalendarTab.value ? [CALENDAR_TAB] : []),
        MAIL_TAB,
        ...(hasMessagesTab.value ? [MESSAGES_TAB] : []),
        ...(hasProposalsTab.value ? [PROPOSALS_TAB] : []),
        ...profileRegistrations.value.filter(isRegistrationVisible).map(registeredTabId),
    ];
    const requestedTab = tabFromUrl(page.url);
    const activeTabId = ref(
        securityOnly
            ? SECURITY_TAB
            : requestedTab !== null && visibleTabIds.includes(requestedTab)
              ? requestedTab
              : DEFAULT_TAB
    );

    const securityTab = (): ProfileTab => ({
        id: SECURITY_TAB,
        label: t('auth.profile.tabs.security'),
        icon: 'lock' as ProfileTabIcon,
    });

    const tabs = computed<ProfileTab[]>(() => {
        if (securityOnly) {
            return [securityTab()];
        }

        const baseTabs: ProfileTab[] = [
            {
                id: 'account',
                label: t('auth.profile.tabs.account'),
                icon: 'user' as ProfileTabIcon,
            },
        ];

        baseTabs.push(securityTab());

        if (hasCalendarTab.value) {
            baseTabs.push({
                id: CALENDAR_TAB,
                label: t('auth.profile.tabs.calendar'),
                icon: 'calendar' as ProfileTabIcon,
            });
        }

        baseTabs.push({
            id: MAIL_TAB,
            label: t('auth.profile.tabs.mail'),
            icon: 'envelope' as ProfileTabIcon,
        });

        if (hasMessagesTab.value) {
            baseTabs.push({
                id: MESSAGES_TAB,
                label: t('auth.profile.tabs.messages'),
                icon: 'envelope' as ProfileTabIcon,
            });
        }

        if (hasProposalsTab.value) {
            baseTabs.push({
                id: PROPOSALS_TAB,
                label: t('auth.profile.tabs.proposals'),
                icon: 'pencil-square' as ProfileTabIcon,
            });
        }

        // Add module tabs from profile-sections slot
        const moduleSlots = getSlotComponents('profile-sections');
        for (const slot of moduleSlots) {
            if (slot.registration.profileTab) {
                const meta = slot.registration.profileTab;
                if (!isTabVisible(meta, slot.props)) {
                    continue;
                }
                const badge = meta.badgeKey
                    ? (slot.props[meta.badgeKey] as number | undefined)
                    : undefined;

                // Use explicit tabId if provided, otherwise fall back to module name
                const tabId = meta.tabId ?? slot.registration.module;

                const tab: ProfileTab = {
                    id: tabId,
                    label: t(meta.labelKey),
                    icon: meta.icon,
                    isModuleTab: true,
                };

                if (badge !== undefined) {
                    tab.badge = badge;
                }

                // Add parentId if specified for visual hierarchy
                if (meta.parentId) {
                    tab.parentId = meta.parentId;
                }

                baseTabs.push(tab);
            }
        }

        return baseTabs;
    });

    const activeTab = computed(() => tabs.value.find((tab) => tab.id === activeTabId.value));

    // A visit or partial reload can hide the tab that is open (e.g. the last pending item was
    // handled): go back to the account tab, only for registered tabs, never for ones still loading
    watch(
        () =>
            profileRegistrations.value
                .filter((registration) => !isRegistrationVisible(registration))
                .map(registeredTabId),
        (hiddenIds) => {
            if (hiddenIds.includes(activeTabId.value)) {
                setActiveTab(DEFAULT_TAB);
            }
        }
    );

    const mailPreferencesFailed = ref(false);
    let cancelMailLoad: (() => void) | null = null;

    // The server only sends `mailPreferences` for `?tab=mail` (listing the categories checks
    // permissions the other tabs never need), so opening the tab from another one must ask for
    // them: a partial reload of that prop alone, which also puts `?tab=mail` in the address bar
    function loadMailPreferences(): void {
        mailPreferencesFailed.value = false;
        const fail = (): false => {
            mailPreferencesFailed.value = true;

            // Shown inside the tab instead of Inertia's error dialog
            return false;
        };

        router.visit(urlWithTab(page.url, MAIL_TAB), {
            only: ['mailPreferences'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onCancelToken: (token) => {
                cancelMailLoad = (): void => token.cancel();
            },
            onError: fail,
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () => {
                cancelMailLoad = null;
            },
        });
    }

    function setActiveTab(id: string): void {
        activeTabId.value = id;

        // Leaving the tab while its preferences load: the reload would put `?tab=mail` back
        cancelMailLoad?.();
        cancelMailLoad = null;

        if (id === MAIL_TAB && page.props.mailPreferences == null) {
            loadMailPreferences();

            return;
        }

        router.replace({
            url: urlWithTab(page.url, id),
            preserveScroll: true,
            preserveState: true,
        });
    }

    function isActiveTab(id: string): boolean {
        return activeTabId.value === id;
    }

    return {
        tabs,
        activeTabId,
        activeTab,
        setActiveTab,
        isActiveTab,
        mailPreferencesFailed,
        loadMailPreferences,
    };
}
