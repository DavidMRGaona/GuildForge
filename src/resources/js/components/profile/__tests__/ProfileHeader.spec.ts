import { describe, expect, it, onTestFinished, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { createI18n } from 'vue-i18n';
import ProfileHeader from '../ProfileHeader.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import type { User } from '@/types/models';
import { useNotifications } from '@/composables/useNotifications';

const forms = vi.hoisted(() => ({ created: [] as Record<string, unknown>[] }));

const page = reactive<{ props: { auth: { user: User | null } } }>({
    props: { auth: { user: null } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    Link: { template: '<a><slot /></a>' },
    useForm: <T extends object>(data: T): T & { processing: boolean; post: () => void } => {
        const form = { ...data, processing: false, post: vi.fn() };
        forms.created.push(form);

        return form;
    },
}));

const user: User = {
    id: '1',
    name: 'John Doe',
    displayName: null,
    email: 'john@example.com',
    pendingEmail: 'new@example.com',
    avatarPublicId: null,
    emailVerified: true,
    createdAt: '2026-01-01T00:00:00Z',
    roles: ['member'],
    permissions: [],
};

const OWN_PATH = '/miembros/ana-ejemplo';

/** `undefined` leaves the shared prop out, as an older core would */
function mountHeader(
    publicProfilePath: string | null | undefined,
    bannerPublicId: string | null = null
): ReturnType<typeof mount> {
    const shared: User = { ...user };
    if (publicProfilePath !== undefined) {
        shared.publicProfilePath = publicProfilePath;
    }
    page.props.auth.user = shared;
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(ProfileHeader, {
        props: { user, bannerPublicId },
        global: { plugins: [i18n], stubs: { HelpLink: true } },
    });
}

function classesOf(element: Element): string[] {
    return Array.from(element.classList);
}

describe('ProfileHeader', () => {
    // Theme tokens flip with the site palette and the theme; a neutral-* / dark: pair gave 4.18:1 in light mode (#269)
    it('draws the member-since chip with theme tokens that stay readable on the muted header', () => {
        const wrapper = mountHeader(OWN_PATH);
        const chip = wrapper.get('p.rounded-full').element;

        expect(classesOf(chip)).toEqual(
            expect.arrayContaining([
                'bg-surface',
                'border',
                'border-default',
                'text-base-secondary',
            ])
        );
        expect(classesOf(chip).filter((name) => /^(dark:|bg-neutral-)/.test(name))).toEqual([]);
    });

    it('paints the header with the muted token in both themes', () => {
        const header = mountHeader(OWN_PATH).element as Element;

        expect(classesOf(header)).toContain('bg-muted');
        expect(classesOf(header).filter((name) => /^(dark:bg-|bg-neutral-)/.test(name))).toEqual(
            []
        );
    });

    // Sending the account fields with the photo cancelled a pending email change (#279)
    it('uploads the photo without the name or the email', async () => {
        forms.created.length = 0;
        const wrapper = mountHeader(OWN_PATH);
        const input = wrapper.get('input[type="file"]');
        const file = new File(['image'], 'avatar.png', { type: 'image/png' });
        Object.defineProperty(input.element, 'files', { value: [file] });
        URL.createObjectURL = vi.fn(() => 'blob:avatar');

        await input.trigger('change');

        const form = forms.created.at(-1);
        expect(form?.post).toHaveBeenCalledWith('/perfil', expect.anything());
        expect(form).toMatchObject({ avatar: file });
        expect(form).not.toHaveProperty('email');
        expect(form).not.toHaveProperty('name');
        expect(form).not.toHaveProperty('display_name');
    });

    // core#968: the server names the formats it takes; a generic message would hide why
    it.each([
        [
            {
                avatar: 'Este formato de imagen no se admite. Formatos admitidos: JPEG, PNG, WebP, GIF.',
            },
            'Este formato de imagen no se admite. Formatos admitidos: JPEG, PNG, WebP, GIF.',
        ],
        [{}, es.auth.profile.avatarError],
    ])('shows why the photo was refused (%o)', async (errors, shown) => {
        forms.created.length = 0;
        const createObjectURL = URL.createObjectURL;
        onTestFinished(() => {
            URL.createObjectURL = createObjectURL;
        });
        const { notifications, clearAll } = useNotifications();
        clearAll();
        const wrapper = mountHeader(OWN_PATH);
        const input = wrapper.get('input[type="file"]');
        Object.defineProperty(input.element, 'files', {
            value: [new File(['image'], 'avatar.jpg', { type: 'image/jpeg' })],
        });
        URL.createObjectURL = vi.fn(() => 'blob:avatar');

        await input.trigger('change');

        const post = forms.created.at(-1)?.post as ReturnType<typeof vi.fn>;
        const options = post.mock.calls[0]?.[1] as {
            onError: (errors: Record<string, string>) => void;
        };
        options.onError(errors);

        expect(notifications.value.at(-1)).toMatchObject({ type: 'error', message: shown });
    });

    it('links the profile guide next to the name', () => {
        const link = mountHeader(OWN_PATH).get('h1 + help-link-stub');

        expect(link.attributes('guide')).toBe('core.account.complete-profile');
    });

    describe('public profile access (core#745)', () => {
        it('links «Ver mi perfil público» to the address the server shared', () => {
            const link = mountHeader('/miembros/direccion-elegida').get(
                'a[href="/miembros/direccion-elegida"]'
            );

            expect(link.text()).toBe('Ver mi perfil público');
        });

        it('links the public profile guide next to it', () => {
            const guides = mountHeader(OWN_PATH)
                .findAll('help-link-stub')
                .map((stub) => stub.attributes('guide'));

            expect(guides).toEqual(['core.account.complete-profile', 'core.site.public-profile']);
        });

        it('gives the public profile guide link its own accessible label (WCAG 2.4.4)', () => {
            const stubs = mountHeader(OWN_PATH).findAll('help-link-stub');

            expect(stubs[0]?.attributes('label')).toBeUndefined();
            expect(stubs[1]?.attributes('label')).toBe('Ayuda sobre tu perfil público');
            expect(en.auth.profile.publicProfileHelp).toBe('Help about your public profile');
        });

        it.each([
            ['null', null],
            ['absent', undefined],
        ])('says nothing about a public profile when the account has none (%s)', (_name, path) => {
            const wrapper = mountHeader(path);

            expect(wrapper.text()).not.toContain('perfil público');
            expect(wrapper.find('a[href^="/miembros"]').exists()).toBe(false);
            expect(wrapper.findAll('help-link-stub')).toHaveLength(1);
        });

        it('translates the link', () => {
            expect(en.auth.profile.viewPublicProfile).toBe('View my public profile');
            expect(es.auth.profile.viewPublicProfile).toBe('Ver mi perfil público');
        });
    });

    describe('banner of the public profile (core#764)', () => {
        const BANNER = 'profiles/banners/2026/11/b.jpg';

        it('keeps the plain band without a banner', () => {
            const wrapper = mountHeader(OWN_PATH);

            expect(wrapper.find('[data-testid="profile-banner"]').exists()).toBe(false);
            expect(classesOf(wrapper.get('h1').element)).toContain('text-base-primary');
        });

        it('puts the banner behind the band, cropped like the public profile, behind a veil', () => {
            const wrapper = mountHeader(OWN_PATH, BANNER);

            const banner = wrapper.get('[data-testid="profile-banner"]');
            expect(banner.attributes('src')).toContain('w_1500,h_500,c_fill,g_auto');
            expect(banner.attributes('src')).toContain('/profiles/banners/2026/11/b');
            expect(banner.attributes('alt')).toBe('');
            expect(wrapper.find('[data-testid="profile-banner-veil"]').exists()).toBe(true);
        });

        it('writes the name and the email in white over the banner', () => {
            const wrapper = mountHeader(OWN_PATH, BANNER);

            expect(classesOf(wrapper.get('h1').element)).toContain('text-white');
            expect(classesOf(wrapper.get('h1').element)).not.toContain('text-base-primary');
            const email = wrapper.get('[data-testid="profile-email"]').element;
            expect(classesOf(email)).toContain('text-white');
            expect(classesOf(email)).not.toContain('text-base-secondary');
        });

        it('sets the public profile link and the help links on the surface colour over the banner', () => {
            const wrapper = mountHeader(OWN_PATH, BANNER);

            expect(classesOf(wrapper.get(`a[href="${OWN_PATH}"]`).element)).toContain('bg-surface');
            for (const stub of wrapper.findAll('help-link-stub')) {
                expect(classesOf(stub.element)).toContain('bg-surface');
            }
        });

        it('leaves the link and the help links as they were without a banner', () => {
            const wrapper = mountHeader(OWN_PATH);

            expect(classesOf(wrapper.get(`a[href="${OWN_PATH}"]`).element)).not.toContain(
                'bg-surface'
            );
            for (const stub of wrapper.findAll('help-link-stub')) {
                expect(classesOf(stub.element)).not.toContain('bg-surface');
            }
        });
    });
});
