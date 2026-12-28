export interface User {
    id: string;
    name: string;
    displayName: string | null;
    email: string;
    pendingEmail: string | null;
    avatarPublicId: string | null;
    emailVerified: boolean;
    createdAt: string;
    /** Array of role names assigned to the user */
    roles?: string[];
    /** Array of permission keys the user has */
    permissions?: string[];
    /**
     * Shared `auth.user` only: true while the account must verify its email before using the
     * authenticated part of the site (the server's EmailVerificationPolicy decision). Absent
     * from cores older than 3.10: read it through useAuth().mustVerifyEmail, which defaults to false.
     */
    mustVerifyEmail?: boolean;
    /**
     * Shared `auth.user` only: the address a verification link goes to, the pending new
     * address when one awaits confirmation, otherwise `email`.
     */
    verificationEmail?: string;
    /**
     * Shared `auth.user` only (core#1032): seconds until another verification link may be asked
     * for, 0 when it may now; `null` when the email is verified or the limits cannot be read.
     */
    verificationLinkAvailableIn?: number | null;
    /**
     * Shared `auth.user` only (core#745): the path of the account's own public profile, worked out by
     * the server; `null` when the account has no public profile. Use it as it comes, never build it.
     * Absent from cores older than the release with #745.
     */
    publicProfilePath?: string | null;
}

export interface AuthSettings {
    registrationEnabled: boolean;
    loginEnabled: boolean;
    emailVerificationRequired: boolean;
}

/**
 * An optional field a module adds to the registration form (core#699). Only checkboxes for now,
 * always unticked when the page opens.
 */
export interface RegistrationField {
    key: string;
    label: string;
    description: string | null;
    type: 'checkbox';
}

/** What the registration form tells about the data it asks for (core#1308) */
export interface RegistrationPrivacyNotice {
    controller: string;
    email: string | null;
    /** An unpublished policy answers 404, so it is not linked */
    policyPublished: boolean;
}

export interface RegisterFormData {
    name: string;
    /** The public name (core#855): required, the account name is never published */
    display_name: string;
    email: string;
    password: string;
    password_confirmation: string;
    /** Only read by the server while the terms are asked for (core#1308) */
    accept_terms?: boolean;
    /** Module fields keyed by field key (`<module>.<name>`); optional, so older callers keep compiling */
    registration_fields?: Record<string, boolean>;
}

export interface LoginFormData {
    email: string;
    password: string;
    remember: boolean;
}

/** The second step of signing in (core#770): a code from the app, or a recovery code */
export interface TwoFactorChallengeFormData {
    code: string;
    recovery: boolean;
}

export interface ForgotPasswordFormData {
    email: string;
}

export interface ResetPasswordFormData {
    token: string;
    email: string;
    password: string;
    password_confirmation: string;
}

export interface UpdateProfileFormData {
    name: string;
    display_name: string | null;
    email: string;
    avatar: File | null;
}

export interface ChangePasswordFormData {
    current_password: string;
    password: string;
    password_confirmation: string;
}

export interface Tag {
    id: string;
    name: string;
    slug: string;
    color: string;
    parentId: string | null;
}

export interface DownloadLink {
    label: string;
    url: string;
    description: string;
}

export interface Event {
    id: string;
    title: string;
    slug: string;
    description: string;
    startDate: string;
    endDate: string;
    location: string | null;
    imagePublicId: string | null;
    memberPrice: number | null;
    nonMemberPrice: number | null;
    isPublished: boolean;
    createdAt: string;
    updatedAt: string;
    downloadLinks: DownloadLink[];
    tags: Tag[];
}

/** Who signs an article: the author's public name, or the site's when there is none. */
export interface ArticleAuthor {
    displayName: string;
    avatarPublicId: string | null;
}

export interface Article {
    id: string;
    title: string;
    slug: string;
    content: string;
    excerpt: string | null;
    featuredImagePublicId: string | null;
    isPublished: boolean;
    publishedAt: string | null;
    author: ArticleAuthor;
    createdAt: string;
    updatedAt: string;
    tags: Tag[];
}

export interface Gallery {
    id: string;
    title: string;
    slug: string;
    description: string | null;
    coverImagePublicId: string | null;
    isPublished: boolean;
    photos?: Photo[];
    photoCount?: number;
    createdAt: string;
    updatedAt: string;
    tags: Tag[];
}

export interface Photo {
    id: string;
    imagePublicId: string;
    caption: string | null;
    sortOrder: number;
}

export interface HeroSlide {
    id: string;
    title: string;
    subtitle: string | null;
    buttonText: string | null;
    buttonUrl: string | null;
    imagePublicId: string | null;
}

export interface EventFilters {
    search?: string;
    upcoming?: boolean;
    tags?: string[];
    page?: number;
}

export interface ArticleFilters {
    search?: string;
    authorId?: string;
    tags?: string[];
    page?: number;
}

export interface GalleryFilters {
    search?: string;
    tags?: string[];
    page?: number;
}

/** Semantic color token for a calendar source, resolved via CSS variables. */
export type CalendarSourceColor = 'primary' | 'accent' | 'info' | 'success' | 'warning' | 'neutral';

/**
 * Icons the core knows how to render for a source-provided meta row.
 * Unknown values fall back to a neutral icon, so a module can be ahead of the core.
 */
export type CalendarEntryMetaIcon = 'dice' | 'user' | 'users' | 'monitor' | 'clock' | 'map-pin';

/**
 * A labelled row a calendar source attaches to an entry, already translated
 * by the backend. The frontend renders these generically, without knowing the
 * source (game system, players, format, ...).
 */
export interface CalendarEntryMetaItem {
    /** A `CalendarEntryMetaIcon`, or any name a newer module sends (rendered with the fallback icon). */
    icon: string;
    label: string;
    value: string;
}

/**
 * Links that add an entry to a personal calendar, built by the backend
 * (`AddToCalendarLinksFactoryInterface`). `ics` is null when the entry's
 * source cannot be downloaded on its own.
 */
export interface AddToCalendarLinks {
    google: string;
    outlook: string;
    ics: string | null;
}

/**
 * The entry another one hangs from (the event of a game session), as the
 * public calendar shows it. Null when it hangs from nothing the calendar shows.
 */
export interface CalendarEntryParent {
    sourceType: string;
    id: string;
    title: string;
    url: string;
}

/**
 * The children of one source counted inside a parent of the same answer,
 * named by their source («2 partidas»). `icon` is a `CalendarEntryMetaIcon`,
 * any newer name (drawn with the fallback icon) or null for none.
 */
export interface CalendarChildGroup {
    sourceType: string;
    count: number;
    label: string;
    icon: string | null;
}

export interface CalendarEntry {
    id: string;
    /** Generic source identifier (e.g. 'event', 'game-table'). Frontend stays agnostic of module types. */
    sourceType: string;
    sourceLabel: string;
    color: CalendarSourceColor;
    title: string;
    /** Only present on core event entries; other sources (e.g. game tables) don't send it. */
    slug?: string;
    description: string;
    start: string;
    end: string | null;
    location: string | null;
    imagePublicId: string | null;
    memberPrice?: number | null;
    nonMemberPrice?: number | null;
    url: string;
    tags: Tag[];
    /** Source-specific rows (e.g. game system, players); absent on core events. */
    meta?: CalendarEntryMetaItem[];
    calendarLinks?: AddToCalendarLinks;
    /** The entry this one hangs from (core#1044); absent from older answers. */
    parent?: CalendarEntryParent | null;
    /** Children counted under this entry in the same answer. */
    childGroups?: CalendarChildGroup[];
}

/** @deprecated Use CalendarEntry instead */
export type CalendarEvent = CalendarEntry;

export type ActivityIcon =
    | 'dice'
    | 'sword'
    | 'book'
    | 'users'
    | 'calendar'
    | 'map'
    | 'trophy'
    | 'puzzle'
    | 'sparkles'
    | 'heart';

export interface Activity {
    icon: ActivityIcon;
    title: string;
    description: string;
}

export interface JoinStep {
    title: string;
    description: string | null;
}

export interface ContactFormData {
    name: string;
    email: string;
    message: string;
    website: string; // Honeypot field - should be empty
}

export interface SocialMediaLinks {
    facebook?: string | undefined;
    instagram?: string | undefined;
    twitter?: string | undefined;
    discord?: string | undefined;
    tiktok?: string | undefined;
    bluesky?: string | undefined;
    telegram?: string | undefined;
    whatsapp?: string | undefined;
    youtube?: string | undefined;
    twitch?: string | undefined;
}
