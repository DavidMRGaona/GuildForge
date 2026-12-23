import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import AddToCalendarMenu from '../AddToCalendarMenu.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { AddToCalendarLinks } from '@/types/models';

const recordUsage = vi.hoisted(() => vi.fn());

vi.mock('@/utils/analytics/tracker', () => ({ recordUsage }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): { url: string } => ({ url: '/' }),
}));

const links: AddToCalendarLinks = {
    google: 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=Torneo',
    outlook: 'https://outlook.live.com/calendar/0/deeplink/compose?subject=Torneo',
    ics: '/calendario/event/0198a1b2-0000-7000-8000-000000000001.ics',
};

let wrapper: VueWrapper | null = null;

function mountMenu(menuLinks: AddToCalendarLinks = links, block = false): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });
    wrapper = mount(AddToCalendarMenu, {
        props: { links: menuLinks, block },
        global: { plugins: [i18n] },
        attachTo: document.body,
    });

    return wrapper;
}

afterEach(() => {
    recordUsage.mockClear();
    wrapper?.unmount();
    wrapper = null;
});

describe('AddToCalendarMenu', () => {
    it('starts closed', () => {
        const menu = mountMenu();

        expect(menu.get('button').attributes('aria-expanded')).toBe('false');
        expect(menu.find('[role="menu"]').exists()).toBe(false);
    });

    it('draws the trigger as a small outline button, like the other secondary actions', () => {
        const menu = mountMenu();

        const trigger = menu.getComponent(BaseButton);
        expect(trigger.props('variant')).toBe('outline');
        expect(trigger.props('size')).toBe('sm');
    });

    it('offers Google, Outlook and the .ics download', async () => {
        const menu = mountMenu();

        await menu.get('button').trigger('click');

        const items = menu.findAll('[role="menuitem"]');
        expect(items.map((item) => item.attributes('href'))).toEqual([
            links.google,
            links.outlook,
            links.ics,
        ]);
        expect(items[0]?.attributes('target')).toBe('_blank');
        expect(items[0]?.attributes('rel')).toContain('noopener');
        expect(items[2]?.attributes('target')).toBeUndefined();
    });

    it('lets the text of each option wrap, so it fits a menu as narrow as its button', async () => {
        const menu = mountMenu();

        await menu.get('button').trigger('click');

        for (const item of menu.findAll('[role="menuitem"]')) {
            expect(item.classes()).not.toContain('whitespace-nowrap');
        }
    });

    it('is never wider than a full-width button, however narrow', async () => {
        const menu = mountMenu(links, true);

        await menu.get('button').trigger('click');

        const panel = menu.get('[role="menu"]').element.parentElement;
        expect(panel?.classList).toContain('inset-x-0');
        expect(panel?.className).not.toMatch(/\bmin-w-/);
    });

    it('leaves out the download when the entry cannot be downloaded', async () => {
        const menu = mountMenu({ ...links, ics: null });

        await menu.get('button').trigger('click');

        expect(menu.findAll('[role="menuitem"]')).toHaveLength(2);
    });

    it('closes with Escape and gives focus back to the button', async () => {
        const menu = mountMenu();
        await menu.get('button').trigger('click');

        await menu.get('[role="menu"]').trigger('keydown', { key: 'Escape' });

        expect(menu.find('[role="menu"]').exists()).toBe(false);
        expect(document.activeElement).toBe(menu.get('button').element);
    });

    it('closes when clicking outside', async () => {
        const menu = mountMenu();
        await menu.get('button').trigger('click');

        document.body.click();
        await menu.vm.$nextTick();

        expect(menu.find('[role="menu"]').exists()).toBe(false);
    });

    it.each([
        [0, 'google'],
        [1, 'outlook'],
        [2, 'ics'],
    ])(
        'records the destination chosen once, and nothing of the entry (%s)',
        async (index, target) => {
            const menu = mountMenu();
            await menu.get('button').trigger('click');
            expect(recordUsage).not.toHaveBeenCalled();

            await menu.findAll('[role="menuitem"]')[index]?.trigger('click');

            expect(recordUsage).toHaveBeenCalledTimes(1);
            expect(recordUsage).toHaveBeenCalledWith('core.calendar.added', { target });
        }
    );

    it('records nothing by opening or closing the menu', async () => {
        const menu = mountMenu();

        await menu.get('button').trigger('click');
        await menu.get('[role="menu"]').trigger('keydown', { key: 'Escape' });

        expect(recordUsage).not.toHaveBeenCalled();
    });
});
