export type ButtonSize = 'sm' | 'md' | 'lg';

export type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'ghost' | 'outline';

/**
 * Size classes of a button, shared by `BaseButton` and the footer's `core.button` block so that
 * both measure the same (core#734). Colours stay with each component.
 */
export const buttonSizeClasses: Record<ButtonSize, string> = {
    sm: 'px-4 py-2 text-sm min-h-[44px] min-w-[44px]',
    md: 'px-4 py-2 text-base min-h-[44px]',
    lg: 'px-6 py-3 text-lg min-h-[44px]',
};

/**
 * Colour classes of each `BaseButton` variant. They live here, not in the component, so that the
 * core's stylesheet compiles them and a module link drawn with `buttonClasses()` gets them too.
 */
export const buttonVariantClasses: Record<ButtonVariant, string> = {
    // Solid, outline or ghost by the site setting: ThemeSettingsService sets these variables
    // (defaults in app.css). The border is an inset ring, so the button keeps its size in every style
    primary:
        'bg-(--button-primary-bg) text-(--button-primary-text) inset-ring inset-ring-(--button-primary-border) hover:bg-(--button-primary-hover-bg) hover:text-(--button-primary-hover-text) focus:ring-primary-500 disabled:opacity-50',
    secondary:
        'bg-muted text-base-primary hover:bg-neutral-200 dark:hover:bg-neutral-700 focus:ring-neutral-400 disabled:opacity-50',
    danger: 'bg-red-600 text-white hover:bg-red-700 focus:ring-red-500 disabled:opacity-50',
    ghost: 'bg-transparent text-base-secondary hover:bg-muted hover:text-base-primary focus:ring-neutral-400 disabled:opacity-50',
    // Secondary actions next to bordered links (module buttons): an inset ring, like the primary
    // border, so it is as tall as the solid buttons beside it
    outline:
        'bg-transparent text-base-primary inset-ring inset-ring-(--color-border) hover:bg-muted focus:ring-neutral-400 disabled:opacity-50',
};

export interface ButtonClassOptions {
    variant?: ButtonVariant;
    size?: ButtonSize;
    /** The whole width of its container, as the actions beside an event (core#893) */
    block?: boolean;
}

/**
 * Every class of a `BaseButton`, for an element that cannot be one: an Inertia `<Link>` or an
 * `<a>` of a module. Public API, so a module's link looks exactly like the core's buttons.
 */
export function buttonClasses(options: ButtonClassOptions = {}): string {
    const { variant = 'primary', size = 'md', block = false } = options;

    return [
        'inline-flex items-center justify-center gap-2 rounded-md font-medium transition-colors',
        'focus:outline-none focus:ring-2 focus:ring-offset-2',
        'disabled:cursor-not-allowed',
        buttonVariantClasses[variant],
        buttonSizeClasses[size],
        block ? 'w-full' : '',
    ]
        .filter((part) => part !== '')
        .join(' ');
}

// CI check for front-end-only changes: this pull request is closed without merging
