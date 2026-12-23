# Component inventory

> Updated: 2026-10-13 | Project: GuildForge core 3.5.1

Icons come from `@lucide/vue` (dynamic ones mapped in `utils/icons.ts`). Components import the icon they need instead of inline SVGs; only the brand logos in `SocialLinks` stay as SVG, because Lucide has no brand icons. Modules reuse `LoadingSpinner` for loading states.

---

## 1. Pages (Inertia)

All pages are located in `src/resources/js/pages/`.

Every page also receives `seo: SeoProps` (`types/seo.ts`), built on the server by `SeoMetadataFactoryInterface`; `useServerSeo()`, called once in `app.ts`, applies it. The tables below omit it.

### Authentication

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Auth/Login.vue` | `/iniciar-sesion` | -- (uses `useForm`) | `useAuth`, `useNotifications`, `useRoutes` | Login form with email/password, "remember" checkbox, conditional link to registration (`authSettings.registrationEnabled`) |
| `Auth/Register.vue` | `/registro` | -- (uses `useForm`) | `useAuth`, `useNotifications`, `useRoutes` | Registration form with name, email, password and confirmation. Conditional link to login (`authSettings.loginEnabled`) |
| `Auth/ForgotPassword.vue` | `/olvide-contrasena` | -- (flash messages via `usePage`) | -- | Password recovery form by email. Shows success message after submission |
| `Auth/ResetPassword.vue` | `/restablecer-contrasena` | `token: string`, `email: string` | -- | Password reset form with token, email, new password and confirmation |
| `Auth/VerifyEmail.vue` | `/verificar-email` | -- (flash messages via `usePage`) | `useAuth`, `useRoutes` | Email verification page (props `email`, `pendingEmail`): says which address the link was sent to, shows flashed `success` and `error`, button to resend email, link to the profile to correct the address, and sign-out button. Accounts that must verify are sent here by the server (`EnsureEmailIsVerifiedWhenRequired`) |

### Events

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Events/Index.vue` | `/eventos` | `events: PaginatedResponse<Event>`, `tags: Tag[]`, `currentTags: string[]` | `usePagination`, `useRoutes` | Paginated event listing with tag filter (`TagFilter`). Pagination with previous/next buttons |
| `Events/Show.vue` | `/eventos/:slug` | `event: Event` | `useEvents`, `useTags`, `useRoutes` | Event detail with hero image, status badges (upcoming/past), tags, date range, location, prices, download links, module slot (`event-detail-actions`), HTML description |

### Articles

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Articles/Index.vue` | `/articulos` | `articles: PaginatedResponse<Article>`, `tags: Tag[]`, `currentTags: string[]` | `usePagination`, `useRoutes` | Paginated article listing with tag filter |
| `Articles/Show.vue` | `/articulos/:slug` | `article: Article` | `useArticles`, `useTags`, `useRoutes` | Article detail with hero image, author avatar, publication date, tags, HTML content |

### Gallery

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Gallery/Index.vue` | `/galeria` | `galleries: PaginatedResponse<Gallery>`, `tags: Tag[]`, `currentTags: string[]` | `usePagination`, `useRoutes` | Paginated gallery listing with tag filter |
| `Gallery/Show.vue` | `/galeria/:slug` | `gallery: Gallery` | `useLightbox`, `useGallery`, `useTags`, `useRoutes` | Gallery detail with photo grid, tags, photo count, lightbox for full-screen viewing. `PhotoLightbox` loaded as `defineAsyncComponent` |

### Calendar

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Calendar/Index.vue` | `/calendario` | -- | `useMediaQuery` | Full calendar page. On desktop: calendar (2/3) + side detail panel (1/3). On mobile: calendar + bottom modal for detail. Automatic selection of next event |

### Profile

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Profile/Show.vue` | `/perfil` | `user: User` | `useProfileTabs`, `useModuleSlots`, `useFlashMessages` | User profile with header, tab bar (mobile) / sidebar (desktop), account tab, dynamic module tabs via `profile-sections` slot. Success/error flash messages |

### Search

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Search/Index.vue` | `/buscar` | `query: string`, `type?: string \| null`, `tabs?: SearchTab[]`, `results?: SearchHit[]`, `total?: number`, `page?: number`, `hasMore?: boolean`, `error?: 'minChars' \| null` | -- | Site search: one list ordered by relevance with a tab per type («Todo» first, each with its count), rows of the same shape for every type (`SearchResultItem`), «Ver más resultados» appends the next page (`pagina`, merged prop), empty and minimum-length states, retry when a page fails to load. Meta `noindex,nofollow` |

### Legal

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Legal/Show.vue` | (dynamic) | `title: string`, `content: string`, `lastUpdated: string \| null` | -- | Renders legal pages (legal notice, privacy, cookies) with HTML content and last updated date |

### Other

| Page | Route | Props | Composables | Features |
|------|-------|-------|-------------|----------|
| `Home.vue` | `/` | `heroSlides: HeroSlide[]`, `events: Event[]`, `eventsArePast: boolean` (past events are shown when there are no upcoming ones), `latestArticles: Article[]`, `featuredGallery: Gallery \| null` | `useLightbox`, `useRoutes` | Home page with hero slider, events section (grid + compact calendar), recent articles, featured gallery in asymmetric mosaic with lightbox |
| `About.vue` | `/nosotros` | `guildName: string`, `aboutHistory: string`, `contactEmail/Phone/Address: string`, `aboutHeroImage: string`, `aboutTagline: string`, `activities: Activity[]`, `joinSteps: JoinStep[]`, `social*: string`, `location: object \| null` | -- | "About us" page with hero image, association activities, history (HTML), steps to join (horizontal/vertical timeline), contact (email, phone, address, social media), contact form, Leaflet map |
| `Maintenance.vue` | (any public URL while maintenance mode is on, status 503) | `message: string \| null` | -- | Rendered by `EnsureSiteIsNotInMaintenance`. Uses `AuthLayout` without the back link; falls back to `maintenance.defaultMessage` when the admin left no message |

---

## 2. Layouts

Located in `src/resources/js/layouts/`.

### DefaultLayout

- **File**: `DefaultLayout.vue`
- **Slots**: `default` (main content)
- **Applied by**: the app, not the pages. `createInertiaApp({ layout })` (`utils/pageLayout.ts`) renders it around every core page that declares no layout and around module pages whose prefix sets `usesCoreLayout`; it persists across visits, so components in it use `useOnNavigate()` to reset state tied to the previous page (open menus, the verification banner's feedback)
- **Shared functionality**:
  - Injects dynamic theme CSS variables
  - Font files come with app.css (`resources/css/fonts.css`, core#557); the layout only injects the variables that pick the family
  - "Skip to content" link for accessibility
  - Initializes and observes theme changes (`useAppStore`)
  - Manages dynamic favicons (`useFavicons`)
  - Module slots: `before-header`, `after-header`, `before-content`, `after-content`, `before-footer`, `after-footer`
  - Includes `TheHeader`, `VerificationBanner` (under the header), `TheFooter`, `NotificationToast`

### AuthLayout

- **File**: `AuthLayout.vue`
- **Props**: `title?: string`, `subtitle?: string`, `showBackLink?: boolean` (default: `true`), typed as `AuthLayoutProps` (`types/layouts.ts`)
- **Usage**: persistent layout of the auth pages and the maintenance page: `defineOptions({ layout: AuthLayout })` plus `setLayoutProps<AuthLayoutProps>({ title, subtitle })`; Inertia resets the props on every page change
- **Slots**: `default` (form)
- **Shared functionality**:
  - Same theme and font injection as `DefaultLayout`
  - Vertical centering, link to app logo/name
  - "Back to home" link (hidden with `showBackLink: false`, as on the maintenance page)
  - No header/footer (minimalist auth design)

---

## 3. Components

Located in `src/resources/js/components/`.

### Layout

#### TheHeader

- **File**: `layout/TheHeader.vue`
- **Props**: --
- **Emits**: --
- **Features**: Logo with light/dark support, desktop navigation (`TheNavigation`), search button, theme selector (system/light/dark) with dropdown, `UserDropdown` or `AuthLinks` based on authentication, mobile hamburger menu with the same options

#### TheFooter

- **File**: `layout/TheFooter.vue`
- **Props**: --
- **Emits**: --
- **Features**: Footer navigation links (configurable from backend, with fallback), copyright with dynamic year, "made with" text, social media links via `SocialLinks`

#### TheNavigation

- **File**: `layout/TheNavigation.vue`
- **Props**: `mobile?: boolean` (default: `false`)
- **Emits**: `navigate`
- **Features**: Renders backend menu items (Inertia shared props `navigation.header`) with fallback to default links. Dropdown support (`NavDropdown`) for items with children. Marks active item based on current URL. Horizontal (desktop) or vertical (mobile) layout

#### NavDropdown

- **File**: `layout/NavDropdown.vue`
- **Props**: `item: MenuItem`, `mobile?: boolean`
- **Emits**: `navigate`
- **Features**: Navigation dropdown for items with children

#### AuthLinks

- **File**: `layout/AuthLinks.vue`
- **Props**: `mobile?: boolean`
- **Emits**: `navigate`
- **Features**: Login/registration links for unauthenticated users

#### UserDropdown

- **File**: `layout/UserDropdown.vue`
- **Props**: --
- **Emits**: `navigate`
- **Features**: Authenticated user dropdown with avatar, name, links to profile, admin panel (if authorized), logout

#### VerificationBanner

- **File**: `layout/VerificationBanner.vue`
- **Props**: --
- **Emits**: --
- **Features**: Rendered by `DefaultLayout` under the header only while `useAuth().mustVerifyEmail` is true (never on `Auth/VerifyEmail`). Says the account must verify its email and where the link was sent (`auth.user.verificationEmail`), *Reenviar enlace* (POST `/verificar-email/reenviar`, states sending / sent / too many requests / error, handled without Inertia's error dialog; a partial reload `only: ['auth']`, so the page does not also show the resend flash, which the reload consumes) and *Más información* (link to `/verificar-email`). Warning colours (`bg-warning-light`, `border-warning`) with `text-base-primary` for contrast in light and dark mode; text inside a `role="status"` region

#### ModuleSlot

- **File**: `layout/ModuleSlot.vue`
- **Props**: `name: SlotPosition`
- **Emits**: --
- **Features**: Extension point for modules. Resolves and renders module components registered for the given position. Uses `Suspense` for async loading. Captures errors per individual component without affecting the rest. Shows errors in development mode

### UI

#### BaseButton

- **File**: `ui/BaseButton.vue`
- **Props**: `variant?: 'primary' | 'secondary' | 'danger' | 'ghost'`, `size?: 'sm' | 'md' | 'lg'`, `disabled?: boolean`, `loading?: boolean`, `type?: 'button' | 'submit' | 'reset'`
- **Emits**: `click`
- **Features**: Reusable button with visual variants, sizes, loading state with built-in spinner (`LoadingSpinner`), minimum 44px for touch accessibility

#### BaseCard

- **File**: `ui/BaseCard.vue`
- **Props**: `title?: string`, `subtitle?: string`, `padding?: boolean` (default: `true`)
- **Slots**: `default`, `header`, `footer`
- **Features**: Card with shadow, rounded border, optional header with title/subtitle, optional footer with muted background

#### LoadingSpinner

- **File**: `ui/LoadingSpinner.vue`
- **Props**: `size?: 'sm' | 'md' | 'lg'`, `color?: string` (default: `'text-primary'`)
- **Features**: Spinning `LoaderCircle` (Lucide) with `role="status"` and hidden text for screen readers

#### TagBadge

- **File**: `ui/TagBadge.vue`
- **Props**: `tag: Tag`, `linkable?: boolean`, `size?: 'sm' | 'md'`, `badgeStyle?: 'solid' | 'subtle' | 'overlay'`, `variant?: 'category' | 'tag'`, `contentType?: 'events' | 'articles' | 'galleries'`
- **Features**: Tag badge with dynamic color. "Subtle" style calculates opacity and contrast based on light/dark mode. "Overlay" style for use on images with `backdrop-filter`. If `linkable`, links to the section filtered by that tag

#### TagList

- **File**: `ui/TagList.vue`
- **Props**: `tags: Tag[]`, `maxVisible?: number` (default: 3), `linkable?: boolean`, `size?: 'sm' | 'md'`, `variant?: 'category' | 'tag'`, `contentType?: string`
- **Features**: List of `TagBadge` with truncation to N visible and a "+N" counter for the rest

#### TagFilter

- **File**: `ui/TagFilter.vue`
- **Props**: `tags: Tag[]`, `currentTags: string[]`, `basePath: string`
- **Features**: Tag filter bar with multiple selection. "All" button to clear. Navigates with Inertia preserving state and scroll. Dynamic styles by tag color with selection ring

#### NotificationToast

- **File**: `ui/NotificationToast.vue`
- **Props**: -- (reads global state from `useNotifications`)
- **Features**: Toast notification system positioned in upper-right corner. Types: success, error, warning, info. Enter/exit transitions. Close button. Type-based icon (Lucide). `Teleport` to body

#### EmptyState

- **File**: `ui/EmptyState.vue`
- **Props**: `icon: 'book' | 'calendar' | 'document' | 'photo' | 'trophy'`, `title: string`, `description?: string`
- **Slots**: `default` (actions)
- **Features**: Empty state with icon (Lucide), title, optional description and slot for action buttons

#### ConfirmDialog

- **File**: `ui/ConfirmDialog.vue`
- **Props**: `modelValue: boolean`, `title: string`, `message: string`, `confirmLabel?: string`, `cancelLabel?: string`, `confirmVariant?: 'primary' | 'danger'`
- **Emits**: `update:modelValue`, `confirm`, `cancel`
- **Features**: Confirmation modal dialog with native `<dialog>`

#### ImagePlaceholder

- **File**: `ui/ImagePlaceholder.vue`
- **Props**: `variant: 'event' | 'article' | 'gallery'`, `height?: string`, `iconSize?: string`
- **Features**: Image placeholder with gradient and a Lucide icon based on the content type (Calendar, FileText, Image)

#### SocialLinks

- **File**: `ui/SocialLinks.vue`
- **Props**: `links: SocialMediaLinks`, `size?: 'sm' | 'md'`, `variant?: 'light' | 'dark'`
- **Features**: Social media icons (Facebook, Instagram, Twitter/X, Discord, TikTok, Bluesky, Telegram) with inline SVGs. "Dark" variant for dark backgrounds (footer), "light" for light backgrounds

### Events

#### EventCard

- **File**: `events/EventCard.vue`
- **Props**: `event: Event`, `variant?: 'default' | 'compact'`
- **Features**: Event card with image (or placeholder), category badge over image, "upcoming" badge in default variant, visual date badge (day/month) in compact variant. Title, additional tags, date range, location, description excerpt. Full clickable link with hover scale effect

#### EventList

- **File**: `events/EventList.vue`
- **Props**: `events: Event[]`, `columns?: GridColumns` (default: 3)
- **Features**: Responsive grid of `EventCard` with empty state (`EmptyState`). Uses `useGridLayout` for grid classes

#### EventsSection

- **File**: `events/EventsSection.vue`
- **Props**: `events: Event[]`, `maxEvents?: number` (default: 2), `arePast?: boolean` (default: `false`, switches the heading to recent events)
- **Features**: Home page section. 2-column grid with `EventCard` (compact variant) + `CalendarWidget` in the third column. "View all" link

### Articles

#### ArticleCard

- **File**: `articles/ArticleCard.vue`
- **Props**: `article: Article`
- **Features**: Article card with image (or placeholder), category badge over image, title, additional tags, author with publication date, excerpt. Full clickable link

#### ArticleList

- **File**: `articles/ArticleList.vue`
- **Props**: `articles: Article[]`, `columns?: GridColumns` (default: 3)
- **Features**: Responsive grid of `ArticleCard` with empty state. Uses `useGridLayout`

### Gallery

#### GalleryCard

- **File**: `gallery/GalleryCard.vue`
- **Props**: `gallery: Gallery`
- **Features**: Gallery card with cover image (or placeholder), category badge, photo count in bottom badge, title, additional tags, description excerpt

#### GalleryGrid

- **File**: `gallery/GalleryGrid.vue`
- **Props**: `galleries: Gallery[]`, `columns?: GridColumns` (default: 3)
- **Features**: Responsive grid of `GalleryCard` with empty state

#### PhotoLightbox

- **File**: `gallery/PhotoLightbox.vue`
- **Props**: `photos: Photo[]`, `currentIndex: number`, `isOpen: boolean`
- **Emits**: `close`, `next`, `prev`
- **Features**: Full-screen photo viewer. Navigation arrows, close with button or Escape, keyboard arrow navigation, focus trap for accessibility, photo counter, caption, `Teleport` to body. Images loaded with Cloudinary transformations (1920px)

### Calendar

#### CalendarWidget

- **File**: `calendar/CalendarWidget.vue`
- **Props**: --
- **Features**: Compact calendar widget for the home page. Wraps `EventCalendar` in compact mode with tooltips. Click on any event or date navigates to `/calendario`

#### EventCalendar

- **File**: `calendar/EventCalendar.vue`
- **Props**: `compact?: boolean`, `showTooltips?: boolean`, `navigateOnClick?: boolean`, `onlyMine?: boolean`, `initialView?: 'month' | 'list'` (default `month`), `views?: ('month' | 'list')[]` (toolbar buttons when there are two or more), `height?: number | 'auto'`
- **Emits**: `eventSelect`, `calendarClick`, `eventsLoaded`
- **Features**: FullCalendar 7 calendar with the `daygrid`, `list` and `interaction` plugins (the list view is `listMonth`) and the shared look from `calendarTheme.ts`. Loads events via API (`/eventos/calendario`). Event cache for quick access. Dynamic locale support (`useCalendarLocale`). Tooltips on hover (`EventTooltip`). Loading indicator. Configurable toolbar (compact vs full). Month view shows the time range (`18:00–21:00`) above the title; multi-day events show only the title. Each event's `aria-label` carries the time range and the title, since FullCalendar drops the visible time in day cells narrower than 60 px. Compact mode renders one event per day and draws its entries as dots in the `eventContent` slot

#### ModuleEventCalendar

- **File**: `calendar/ModuleEventCalendar.vue` (public API entry for modules)
- **Props**: `initialView?: 'month' | 'list'`, `views?: ('month' | 'list')[]`, `height?: number | 'auto'`, `legend?: boolean` (default `true`)
- **Features**: Narrow wrapper of `EventCalendar` for module pages: every public source, click opens the entry page, legend of activity types below. See `docs/modules/calendar.md`

#### EventDetailPanel

- **File**: `calendar/EventDetailPanel.vue`
- **Props**: `event: CalendarEntry | null`
- **Features**: Side panel for event detail. Shows image, title, tags, date, location, truncated description, prices. "View event" button. Empty state when no event is selected

#### EventTooltip

- **File**: `calendar/EventTooltip.vue`
- **Props**: `event: CalendarEntry | null`, `x: number`, `y: number`, `visible: boolean`
- **Features**: Floating tooltip that follows the cursor. Shows event title, date and location. `Teleport` to body with opacity transition

### Hero

#### HeroSlider

- **File**: `hero/HeroSlider.vue`
- **Props**: `slides: HeroSlide[]`, `autoplayInterval?: number` (default: 5000), `showArrows?: boolean`
- **Features**: Full-screen hero carousel (80vh). Autoplay with pause on hover. Navigation arrows, slide indicators. Each slide with background image (Cloudinary full screen), title, subtitle, button with link. Gradient fallback if no slides. Uses `useHeroSlider`

### Profile

#### ProfileHeader

- **File**: `profile/ProfileHeader.vue`
- **Props**: `user: User`
- **Features**: Profile header with avatar (editable by upload), username, display name, registration date. Built-in avatar change form

#### ProfileSidebar

- **File**: `profile/ProfileSidebar.vue`
- **Props**: `tabs: ProfileTab[]`, `activeTabId: string`
- **Emits**: `select-tab`
- **Features**: Side navigation sidebar (desktop) with icons, labels, optional badges. Support for tab hierarchy (child items with indentation)

#### ProfileTabBar

- **File**: `profile/ProfileTabBar.vue`
- **Props**: `tabs: ProfileTab[]`, `activeTabId: string`
- **Emits**: `select-tab`
- **Features**: Horizontal tab bar (mobile) with horizontal scroll, icons and badges

#### ProfileTabIcon

- **File**: `profile/ProfileTabIcon.vue`
- **Props**: `icon: ProfileTabIcon`
- **Features**: Renders the corresponding Lucide icon for the profile tab type

#### ProfileAccountTab

- **File**: `profile/ProfileAccountTab.vue`
- **Props**: `user: User`
- **Features**: Account tab with two forms: profile information (name, display name, email) and password change. Uses `BaseCard` for visual grouping. Success/error notifications via `useNotifications`. While the account must verify its email (`useVerificationGate().blocked`), the password form is disabled (`fieldset`) with the reason «Para cambiar la contraseña, verifica tu email.» and the «Ver cómo» link to the notice, linked by `aria-describedby`; if the server redirects a change to the notice anyway, no success message is shown

### Forms

#### FormToggle

- **File**: `form/FormToggle.vue`
- **Props**: `modelValue: boolean`, `label?: string`, `disabled?: boolean`, `id?: string`, `name?: string`
- **Emits**: `update:modelValue`
- **Features**: Toggle switch with animation, v-model support, associated label, disabled state

#### FormCheckbox

- **File**: `form/FormCheckbox.vue`
- **Props**: `modelValue: boolean`, `label?: string`, `disabled?: boolean`, `id?: string`, `name?: string`
- **Emits**: `update:modelValue`
- **Features**: Styled checkbox with v-model support, associated label

#### FormCheckboxGroup

- **File**: `form/FormCheckboxGroup.vue`
- **Props**: `modelValue: string[]`, `groups: CheckboxGroup[]`, `collapsible?: boolean`, `defaultOpen?: boolean`, `error?: string`
- **Emits**: `update:modelValue`
- **Features**: Checkbox group organized by collapsible categories (HeadlessUI `Disclosure`). Each group can have severity (mild/moderate/severe). Each option with name and description

#### FormCheckboxWithTooltip

- **File**: `form/FormCheckboxWithTooltip.vue`
- **Props**: `modelValue: string[]`, `value: string`, `label: string`, `description?: string`, `id?: string`
- **Emits**: `update:modelValue`
- **Features**: Checkbox with information tooltip (`FormTooltip`) for extended description

#### FormSelect

- **File**: `form/FormSelect.vue`
- **Props**: `modelValue: string | number | null`, `options: SelectOption[]`, `placeholder?: string`, `disabled?: boolean`, `error?: string`, `id?: string`, `name?: string`, `describedBy?: string`, `searchable?: boolean`
- **Emits**: `update:modelValue`
- **Features**: The site's dropdown, never the browser's list (core#648). Own implementation of the ARIA select-only combobox pattern (arrows, Home/End, Enter, Escape, Tab, type-to-find), list pinned to the button (`usePinnedPanel`, core#636). From 8 options (`SEARCH_THRESHOLD` in `selectOptions.ts`), or with `searchable`, the list starts with a search box that ignores accents and case. `SelectOption` (`value`, `label`, `level?: 0 | 1`, `disabled?`, exported from `@/components/form`): an option with `level: 1` hangs from the level-0 option above it, is drawn indented with a guide line and named with its parent (closed field and `aria-label`); blocks with children are divided; searching a child shows its parent, searching the parent shows all its children. The placeholder is a first option that clears the field (hidden while searching)

#### FormCombobox

- **File**: `form/FormCombobox.vue`
- **Props**: `modelValue: string | number | null`, `options: Option[]`, `optionLabel: string`, `optionValue: string`, `placeholder?: string`, `searchable?: boolean`, `disabled?: boolean`, `error?: string`, `id?: string`
- **Emits**: `update:modelValue`
- **Features**: Combobox with built-in search. HeadlessUI `Combobox` with text-based option filtering

#### FormRadioGroup

- **File**: `form/FormRadioGroup.vue`
- **Props**: `modelValue: string`, `options: RadioOption[]`, `name: string`, `label?: string`, `error?: string`, `disabled?: boolean`
- **Emits**: `update:modelValue`
- **Features**: Radio button group with HeadlessUI `RadioGroup`. Each option with label and optional description

#### FormNumberInput

- **File**: `form/FormNumberInput.vue`
- **Props**: `modelValue: number | null`, `min?: number`, `max?: number`, `step?: number`, `disabled?: boolean`, `error?: string`, `id?: string`, `name?: string`, `required?: boolean`, `placeholder?: string`
- **Emits**: `update:modelValue`
- **Features**: Numeric input with range validation (min/max), configurable step, error state

#### FormTagsInput

- **File**: `form/FormTagsInput.vue`
- **Props**: `modelValue: string[]`, `placeholder?: string`, `maxTags?: number` (default: 10), `maxLength?: number` (default: 200), `disabled?: boolean`, `error?: string`, `id?: string`, `name?: string`
- **Emits**: `update:modelValue`
- **Features**: Tag input with removable chips. Add with Enter, remove with Backspace or button. Tag and length limit

#### FormTooltip

- **File**: `form/FormTooltip.vue`
- **Props**: `content: string`, `position?: 'top' | 'bottom' | 'left' | 'right'`, `maxWidth?: 'xs' | 'sm' | 'md' | 'lg'`
- **Features**: Positionable informational tooltip with text content. Hover activation

### Contact

#### ContactForm

- **File**: `contact/ContactForm.vue`
- **Props**: --
- **Features**: Contact form with name, email, message fields and hidden honeypot field (anti-spam). Sends via Inertia POST to `/contacto`. Displays success/error flash messages. Uses `useNotifications` and `useFlashMessages`

### Map

#### LocationMap

- **File**: `map/LocationMap.vue`
- **Props**: `location: { name: string, address: string, lat: number, lng: number, zoom: number } | null`
- **Features**: Interactive Leaflet map with OpenStreetMap. Marker with popup showing name and address. Async component (`defineAsyncComponent`) for lazy loading

### Search

#### SearchInput

- **File**: `search/SearchInput.vue`
- **Props**: `initialQuery?: string`, `autoFocus?: boolean`
- **Features**: Search input with icon, 300ms debounce, automatic search on typing (min. 2 characters), submit with Enter. Navigates with Inertia preserving state

#### SearchPanel

- **File**: `search/SearchPanel.vue`
- **Props**: `open: boolean` (`v-model:open`), `returnFocus?: (opener) => HTMLElement | null`
- **Features**: Header search panel (full screen on mobile) opened by the magnifier or the `/` key. Asks `GET /buscar/sugerencias` after 200 ms from 2 characters, shows up to 6 suggestions (`SearchSuggestionList`, combobox with arrow keys), Enter opens the active suggestion or `/buscar`

#### SearchTabs, SearchResultItem, SearchSuggestionList

- **Files**: `search/SearchTabs.vue` (`tabs`, `active`, `query`: plain links, a tab always opens its first page), `search/SearchResultItem.vue` (`hit: SearchHit`: type, title, date and meta line, past mark, highlighted snippet), `search/SearchSuggestionList.vue` (listbox of the panel's suggestions)

---

## 4. Composables

Located in `src/resources/js/composables/`.

### useEvents

- **Parameters**: --
- **Returns**: `{ formatEventDate, formatDateRange, formatEventTime, formatTimeRange, formatSchedule, formatPrice, isUpcoming, getExcerpt, upcomingEvents, pastEvents }`
- **Dependencies**: `vue-i18n`, `stripHtml`
- **Purpose**: Event date formatting (smart range: same day, same month, different month), price formatting in euros, future/past status check, clean text extraction for excerpts, event filtering and sorting

### useArticles

- **Parameters**: --
- **Returns**: `{ formatPublishedDate, getExcerpt, getAuthorDisplayName }`
- **Dependencies**: `vue-i18n`, `stripHtml`
- **Purpose**: Localized publication date formatting, excerpt generation (prioritizes article `excerpt`, fallback to clean content), the name that signs it, already resolved by the server

### useGallery

- **Parameters**: --
- **Returns**: `{ formatGalleryDate, getPhotoCount, getCoverPhoto, getGalleryExcerpt }`
- **Dependencies**: `vue-i18n`
- **Purpose**: Gallery date formatting, photo count text, cover photo retrieval, description truncation

### useLightbox

- **Parameters**: `photos: Ref<Photo[]>`
- **Returns**: `{ isOpen, currentIndex, currentPhoto, open, close, next, prev, goTo }`
- **Dependencies**: Vue reactivity
- **Purpose**: Lightbox state management. Circular navigation between photos, open/close control, body scroll locking on open. Automatic cleanup on `onUnmounted`

### useSeo

- **Exports**: `useServerSeo()`, `removeServerSeoTags()`, `buildSeoHead(seo)`, deprecated `useSeo(options?)`
- **Dependencies**: `@unhead/vue`, Inertia `usePage`
- **Purpose**: Applies the `seo` prop the server builds for each page (`SeoMetadataFactoryInterface`): title, description, canonical URL, Open Graph, Twitter Card and JSON-LD. `app.ts` removes the server-rendered tags (`data-seo-server`) on boot and calls `useServerSeo()` once in the app root, so it follows every navigation; pages do not call it. `useSeo(options)` only applies its options while the server sent the site defaults (modules built for core 3.0)

### usePagination

- **Parameters**: `paginated: MaybeRefOrGetter<PaginatedResponse<T>>`
- **Returns**: `{ firstItemNumber, lastItemNumber, hasPagination, goToPage, goToPrev, goToNext, canGoPrev, canGoNext, isNavigating, handlePrev, handleNext }`
- **Dependencies**: Inertia `router`
- **Purpose**: Reusable pagination logic. Calculates displayed item numbers, checks for pagination, manages page navigation with loading state

### useAuth

- **Parameters**: --
- **Returns**: `{ user, isAuthenticated, isEmailVerified, mustVerifyEmail, isAdmin, isEditor, canManageContent, authSettings, can, canAny, canAll, hasRole, hasAnyRole, logout }`
- **Dependencies**: Inertia `usePage`, `router`
- **Purpose**: Access to authenticated user from Inertia props (read on every access, so it follows visits). Role checks (admin, editor) from the `roles` array. Granular permission system (`can`, `canAny`, `canAll`). Auth configuration (registration/login enabled, email verification). `mustVerifyEmail`: whether this account must verify its email (false for guests). Logout via POST

### useVerificationGate

- **Parameters**: --
- **Returns**: `{ blocked, message, noticeUrl, linkLabel, reason, isVerificationRequired, goToNotice }`
- **Dependencies**: `useAuth`, `useRoutes`, vue-i18n, Inertia `router`
- **Purpose**: For forms and buttons that send to routes closed to accounts that must verify (core 3.10 or later). `blocked` follows `mustVerifyEmail`; `reason(action)` gives the translated reason for a `VerificationGateAction` (`register`, `cancelRegistration`, `book`, `cancelBooking`, `createTable`, `createCampaign`, `checkIn`, `withdraw`, `changePassword`, `form`); `linkLabel` («Ver cómo») and `noticeUrl` build the link to the notice; `isVerificationRequired(error)` recognises the verification 403 (fetch `Response`, parsed body, axios-like error, Inertia `onHttpException` response, or the notice page an Inertia form was redirected to) and `goToNotice()` visits the notice. Usage example in the file's docblock

### useNotifications

- **Parameters**: --
- **Returns**: `{ notifications, addNotification, removeNotification, clearAll, success, error, info, warning }`
- **Dependencies**: Vue reactivity
- **Purpose**: Global toast notification system. Singleton state (module-level `ref`). Auto-removal with configurable timeout (5s default). Type shortcuts (`success()`, `error()`, etc.)

### useTags

- **Parameters**: `tags: MaybeRef<Tag[] | undefined>`
- **Returns**: `{ categoryTag, additionalTags, hasTags }`
- **Dependencies**: --
- **Purpose**: Separation of tags into primary category (first tag without `parentId`) and additional tags (tags with `parentId`). Boolean indicator for whether tags exist

### useRoutes

- **Parameters**: --
- **Returns**: `RouteDefinitions` (object with all application routes)
- **Dependencies**: --
- **Purpose**: Centralized route definitions. Eliminates hardcoded URLs. Public routes, content routes (with `show(slug)` functions), the legal pages (`legal.privacy`, `legal.notice`, `legal.cookies`, `legal.terms`, the URLs of route `legal.show`, pinned by `LegalRoutesInFrontendTest`), authentication, profile, admin and contact routes. All URLs in Spanish

### useHeroSlider

- **Parameters**: `slides: Ref<HeroSlide[]>`, `autoplayInterval?: number` (default: 5000)
- **Returns**: `{ currentIndex, currentSlide, isPlaying, hasMultipleSlides, next, prev, goTo, pause, resume }`
- **Dependencies**: Vue lifecycle hooks
- **Purpose**: Hero carousel logic. Autoplay with configurable interval, pause/resume, circular navigation. Automatic interval cleanup on `onUnmounted`

### useFavicons

- **Parameters**: --
- **Returns**: `void`
- **Dependencies**: `useAppStore`, Inertia `usePage`
- **Purpose**: Dynamic favicon switching based on active theme (light/dark). Supports custom favicons from settings or fallback to static files in `/favicons/{theme}/`

### useFlashMessages

- **Parameters**: --
- **Returns**: `{ success, error, hasMessages }`
- **Dependencies**: Inertia `usePage`
- **Purpose**: Reactive access to server flash messages (`flash.success`, `flash.error`) shared by Inertia

### useProfileTabs

- **Parameters**: --
- **Returns**: `{ tabs, activeTabId, activeTab, setActiveTab, isActiveTab }`
- **Dependencies**: `vue-i18n`, `useModuleSlots`
- **Purpose**: Profile tab management. Base "account" tab + dynamic module tabs from the `profile-sections` slot. Each module can register tabs with icon, label, badge and hierarchy

### useModuleSlots

- **Parameters**: --
- **Returns**: `{ moduleSlots, getSlotComponents, hasSlotComponents }`
- **Dependencies**: Inertia `usePage`, Vue `defineAsyncComponent`
- **Purpose**: Module slot system. Reads module registrations from Inertia props (`moduleSlots`). Resolves module components as async components: in development uses build-time glob with HMR, in production uses dynamic loading via module Vite manifest. Injects module CSS (from the dev server's compilation of the sources in development). Merges static props with Inertia data

### useCalendarLocale

- **Parameters**: --
- **Returns**: `ComputedRef<LocaleInput>`
- **Dependencies**: `vue-i18n`, `@fullcalendar/vue3/locales/es`
- **Purpose**: FullCalendar locale for the active i18n language. The toolbar hints (previous, next, today, each view), the view switcher label, the time grid's timed-section label and the "more" link hint come from `calendar.fullcalendar.*` in the site's translations: FullCalendar 7's Spanish locale gets some wrong ("Mes antes", "Vista del semana") and lacks others, which would show in English ("Timed", "Change view"). Modules bundle it into their build, so a change reaches a module calendar when the module is rebuilt

### useGridLayout

- **Parameters**: `columns: MaybeRefOrGetter<GridColumns>` (1, 2, 3 or 4)
- **Returns**: `{ gridClasses }`
- **Dependencies**: --
- **Purpose**: Responsive CSS grid class generation based on desired column count

### useMediaQuery

- **Parameters**: `query: string` (CSS media query)
- **Returns**: `Ref<boolean>`
- **Dependencies**: `MediaQueryList` API
- **Purpose**: Reactive media query detection. SSR-compatible (returns `false`). Listener cleanup on `onUnmounted`

### useEventDateBadge

- **Parameters**: `localeParam?: MaybeRef<string>` (optional, fallback to i18n locale)
- **Returns**: `{ getDateBadge: (dateString) => { day, month } }`
- **Dependencies**: `vue-i18n` (optional)
- **Purpose**: Generates visual date badge with numeric day and abbreviated month in the active language (ES: ENE, FEB... / EN: JAN, FEB...)

---

## 5. Stores (Pinia)

Located in `src/resources/js/stores/`.

### useAppStore

- **File**: `useAppStore.ts`
- **ID**: `'app'`

| Type | Name | Description |
|------|------|-------------|
| State | `locale` | Active language (`'es' \| 'en'`) |
| State | `isSidebarOpen` | Mobile sidebar state |
| State | `isLoading` | Global loading indicator |
| State | `themeMode` | Theme mode (`'light' \| 'dark' \| 'system'`) |
| State | `systemPrefersDark` | Operating system preference |
| State | `themeSettings` | Server theme configuration (`ThemeSettings \| null`) |
| Getter | `currentLocale` | Current locale |
| Getter | `isDarkMode` | Whether dark mode is active (resolves `system` based on `systemPrefersDark`) |
| Getter | `isThemeToggleVisible` | Whether the theme toggle button should be shown |
| Action | `setLocale(newLocale)` | Changes the language |
| Action | `toggleSidebar()` | Toggles sidebar |
| Action | `setLoading(loading)` | Sets loading state |
| Action | `setThemeSettings(settings)` | Stores server theme configuration |
| Action | `initTheme(serverTheme?)` | Initializes theme: reads localStorage, listens for `prefers-color-scheme`, applies `dark` class |
| Action | `setThemeMode(mode)` | Changes theme mode and persists to localStorage |
| Action | `cycleThemeMode()` | Cycles between system -> light -> dark |

- **Persistence**: `themeMode` is persisted in `localStorage` under the key `'themeMode'`

---

## 6. TypeScript types

Located in `src/resources/js/types/`.

### index.ts

Re-exports `models.ts` and `inertia.d.ts`. Also defines:

| Type | Properties |
|------|------------|
| `PaginatedResponse<T>` | `data: T[]`, `meta: { currentPage, lastPage, perPage, total }`, `links: { first, last, prev, next }` |
| `ApiResponse<T>` | `data: T`, `message?: string` |
| `FlashMessages` | `success?: string`, `error?: string` |

### models.ts

| Type | Main properties |
|------|-----------------|
| `User` | `id`, `name`, `displayName`, `email`, `pendingEmail`, `avatarPublicId`, `emailVerified`, `createdAt`, `roles?: string[]`, `permissions?: string[]` |
| `AuthSettings` | `registrationEnabled`, `loginEnabled`, `emailVerificationRequired` |
| `RegisterFormData` | `name`, `email`, `password`, `password_confirmation` |
| `LoginFormData` | `email`, `password`, `remember` |
| `ForgotPasswordFormData` | `email` |
| `ResetPasswordFormData` | `token`, `email`, `password`, `password_confirmation` |
| `UpdateProfileFormData` | `name`, `display_name`, `email`, `avatar: File \| null` |
| `ChangePasswordFormData` | `current_password`, `password`, `password_confirmation` |
| `Tag` | `id`, `name`, `slug`, `color`, `parentId` |
| `DownloadLink` | `label`, `url`, `description` |
| `Event` | `id`, `title`, `slug`, `description`, `startDate`, `endDate`, `location`, `imagePublicId`, `memberPrice`, `nonMemberPrice`, `isPublished`, `createdAt`, `updatedAt`, `downloadLinks: DownloadLink[]`, `tags: Tag[]` |
| `Article` | `id`, `title`, `slug`, `content`, `excerpt`, `featuredImagePublicId`, `isPublished`, `publishedAt`, `author: ArticleAuthor` (`displayName`, `avatarPublicId`), `createdAt`, `updatedAt`, `tags: Tag[]` |
| `Gallery` | `id`, `title`, `slug`, `description`, `coverImagePublicId`, `isPublished`, `photos?: Photo[]`, `photoCount?: number`, `createdAt`, `updatedAt`, `tags: Tag[]` |
| `Photo` | `id`, `imagePublicId`, `caption`, `sortOrder` |
| `HeroSlide` | `id`, `title`, `subtitle`, `buttonText`, `buttonUrl`, `imagePublicId` |
| `EventFilters` | `search?`, `upcoming?`, `tags?`, `page?` |
| `ArticleFilters` | `search?`, `authorId?`, `tags?`, `page?` |
| `GalleryFilters` | `search?`, `tags?`, `page?` |
| `CalendarEntry` | `id`, `sourceType`, `sourceLabel`, `color: CalendarSourceColor`, `title`, `slug?`, `description`, `start`, `end: string \| null`, `location`, `imagePublicId`, `memberPrice?`, `nonMemberPrice?`, `url`, `tags: Tag[]`. `CalendarEvent` is a deprecated alias |
| `CalendarSourceColor` | `'primary' \| 'accent' \| 'info' \| 'success' \| 'warning' \| 'neutral'` |
| `ActivityIcon` | `'dice' \| 'sword' \| 'book' \| 'users' \| 'calendar' \| 'map' \| 'trophy' \| 'puzzle' \| 'sparkles' \| 'heart'` |
| `Activity` | `icon: ActivityIcon`, `title`, `description` |
| `JoinStep` | `title`, `description` |
| `ContactFormData` | `name`, `email`, `message`, `website` (honeypot) |
| `SocialMediaLinks` | `facebook?`, `instagram?`, `twitter?`, `discord?`, `tiktok?`, `bluesky?`, `telegram?` |

### navigation.ts

| Type | Properties |
|------|------------|
| `MenuItem` | `id`, `label`, `href`, `target: '_self' \| '_blank'`, `icon`, `children: MenuItem[]`, `isActive` |
| `Navigation` | `header: MenuItem[]`, `footer: MenuItem[]` |

### legal.ts

| Type | Properties |
|------|------------|
| `LegalPageProps` | `title`, `content`, `lastUpdated` |

### slots.ts

| Type | Properties |
|------|------------|
| `SlotPosition` | `'before-header' \| 'after-header' \| 'before-content' \| 'after-content' \| 'before-footer' \| 'after-footer' \| 'event-detail-actions' \| 'game-table-registration' \| 'campaign-detail-actions' \| 'profile-sections'` |
| `ProfileTabMeta` | `tabId?`, `icon: ProfileTabIcon`, `labelKey`, `badgeKey?`, `parentId?` |
| `SlotRegistration` | `slot`, `component`, `module`, `order`, `props`, `dataKeys`, `profileTab?` |
| `ModuleSlots` | `Record<string, SlotRegistration[]>` |

### profile.ts

| Type | Properties |
|------|------------|
| `ProfileTab` | `id`, `label`, `icon: ProfileTabIcon`, `badge?`, `isModuleTab?`, `parentId?` |
| `ProfileTabIcon` | `'user' \| 'lock' \| 'dice' \| 'trophy' \| 'calendar' \| 'cog' \| 'pencil-square' \| 'book-open' \| 'envelope' \| 'id-card'` |
| `ProfileTabMetadata` | `icon`, `label`, `order` |

### inertia.d.ts

Extends Inertia `PageProps` with:

| Property | Type |
|----------|------|
| `appName` | `string` |
| `appDescription` | `string` |
| `siteLogoLight` | `string \| null` |
| `siteLogoDark` | `string \| null` |
| `favicons` | `FaviconSettings` |
| `theme` | `ThemeSettings` |
| `auth` | `{ user: User \| null }` |
| `authSettings` | `AuthSettings` |
| `flash` | `{ success?, error?, warning?, info? }` |
| `errors` | `Record<string, string>` |
| `moduleSlots` | `ModuleSlots` |
| `seo` | `SeoProps` (site defaults; each page's own `seo` prop overrides them) |

`HandleInertiaRequests::share()` also sends `navigation` (`{ header, footer }`), `socialLinks`, `modulePages`, `moduleTranslations` and `cloudinary` (`{ cloudName, prefix }`), which are not declared in `inertia.d.ts`; `app.ts` reads the last three from the initial page before boot.

Exported types:

| Type | Properties |
|------|------------|
| `ThemeSettings` | `cssVariables`, `darkModeDefault`, `darkModeToggleVisible`, `fontHeading`, `fontBody` |
| `FaviconSettings` | `light: string \| null`, `dark: string \| null` |

### seo.ts

| Type | Properties |
|------|------------|
| `SeoProps` | `scope: 'site' \| 'page'`, `title`, `fullTitle`, `description`, `canonicalUrl`, `type: 'website' \| 'article'`, `siteName`, `locale`, `image: SeoImage \| null`, `robots`, `extraMeta: SeoMetaTag[]`, `structuredData` |
| `SeoImage` | `url`, `width`, `height`, `alt`, `isLarge` |
| `SeoMetaTag` | `property`, `content` |

### env.d.ts

| Type | Properties |
|------|------------|
| `ImportMetaEnv` | `VITE_CLOUDINARY_CLOUD_NAME`, `VITE_CLOUDINARY_PREFIX` (fallback only; the runtime `cloudinary` prop wins) |

---

## 7. Utilities

Located in `src/resources/js/utils/`.

### cloudinary.ts

| Function | Purpose |
|----------|---------|
| `setCloudinaryConfig(config)` | Stores `{ cloudName, prefix }` from the shared `cloudinary` prop on `globalThis`; `app.ts` calls it before mount, so module bundles read the same values |
| `buildImageUrl(publicId, transformations)` | Generates Cloudinary URL with transformations (width, height, crop, quality, format, gravity, `animated` for `fl_animated`). Uses the runtime config (falls back to `VITE_CLOUDINARY_*`), adds the folder prefix, removes extensions |
| `buildCardImageUrl(publicId)` | Preset: 600x400, fill |
| `buildHeroImageUrl(publicId)` | Preset: 1200x600, fill |
| `buildAvatarUrl(publicId, size)` | Preset: size x size, fill, gravity face; adds `fl_animated` when `isAnimatedAvatar(publicId)` |
| `isAnimatedAvatar(publicId)` | Whether the stored avatar name ends with `-animated` (before the extension), the marker the backend adds to animated avatars |
| `buildGalleryImageUrl(publicId)` | Preset: 800x600, fit |
| `buildMosaicLargeUrl(publicId)` | Preset: 800x600, fill |
| `buildMosaicSmallUrl(publicId)` | Preset: 400x300, fill |
| `buildLightboxImageUrl(publicId)` | Preset: 1920, fit |
| `buildFullScreenHeroImageUrl(publicId)` | Preset: 1920x1080, fill, gravity auto |

### color.ts

| Function | Purpose |
|----------|---------|
| `getLuminance(hex)` | Calculates relative luminance per WCAG 2.0 |
| `getContrastTextColor(hex)` | Determines whether text should be dark or light based on background |
| `hexToRgb(hex)` | Converts hex to `{ r, g, b }` object |
| `adjustColorBrightness(hex, percent)` | Lightens (positive) or darkens (negative) a hex color |

### calendarEntries.ts

| Function | Purpose |
|----------|---------|
| `toFullCalendarEvents(entries)` | Converts `CalendarEntry[]` to FullCalendar events; colours are `var(--calendar-entry-*)` references resolved from the site tokens |
| `toCompactDayEvents(entries)` | One FullCalendar event per venue day carrying the uids of that day's entries (compact widget dots) |
| `expandEntriesPerDay(entries)` | Splits multi-day entries into one entry per day |
| `collapseEntriesByActivityType(entries)` | On days that mix activity types, keeps only the earliest entry of each type (fewer dots in compact views) |
| `extractLegend(entries)` | Unique activity types (label and color) for the legend |

### calendarTheme.ts

| Export | Purpose |
|--------|---------|
| `calendarThemePlugin` | FullCalendar classic theme plugin; also imports `skeleton.css` and the theme stylesheet (its palette is replaced by the `--fc-classic-*` mapping in `app.css`) |
| `calendarClassOptions` | Stable `calendar-*` class hooks (title, buttons, day cells, events, ...) styled in `app.css`; shared with module calendars through `@/`. Events carry `calendar-event--block` (month view), `calendar-event--column` (time grid) and `calendar-event--multiday` (start and end on different venue days); `calendar-event--no-time` hides the month-view time of a multi-day event that starts and ends at the same hour (`06:03 – 06:03`) and of every piece of a multi-day event but the one where it starts |
| `eventTimeRange(event, locale)` | Time range of a timed event in the venue's time zone (`18:00–21:00`, `20:00–01:00` across midnight), empty for all-day events and for multi-day events that start and end at the same hour; used for accessible names |

### csrf.ts

| Function | Purpose |
|----------|---------|
| `csrfHeaders()` | Headers for requests sent with `fetch` outside Inertia: `X-XSRF-TOKEN` from the cookie (the meta tag goes stale after the session is regenerated) |
| `isCsrfFailure(response)` | Whether a response is a 419 CSRF failure |

### datetime.ts

| Export | Purpose |
|--------|---------|
| `VENUE_TIMEZONE` | `'Europe/Madrid'`: dates are always shown in the venue's time zone |
| `venueDayKey(date)`, `addVenueDays(dayKey, days)` | `YYYY-MM-DD` day keys at the venue, and day arithmetic on them |

### moduleStyles.ts

| Function | Purpose |
|----------|---------|
| `attachModuleStylesheet(url)` | Imports a module's compiled stylesheet once, inside the `module-utilities` cascade layer |
| `attachModuleSourceStylesheet(module)` | Development only: attaches the module's `resources/css/module.css` as the dev server compiles it from the sources, through `attachModuleStylesheet()`; nothing for a module without one |
| `refreshModuleStylesheets(path, timestamp)` | Imports again the attached sheets served at `path`; wired to the dev server's CSS updates, which Vite's client only applies to `<link>` elements |

### html.ts

| Function | Purpose |
|----------|---------|
| `stripHtml(html)` | Removes all HTML tags from a string with regex |

### icons.ts

| Export | Purpose |
|--------|---------|
| `activityIconMap` | Mapping of `ActivityIcon` to Lucide components (Dices, Swords, BookOpen, etc.) |
| `emptyStateIconMap` | Mapping of empty state icons to Lucide components |
| `profileTabIconMap` | Mapping of `ProfileTabIcon` to Lucide components |
| `notificationIconMap` | Mapping of `NotificationType` to Lucide components (CircleCheck, CircleAlert, etc.) |

### resolveModulePage.ts

| Function | Purpose |
|----------|---------|
| `setModulePageMapping(mapping)` | Sets the page prefix to module mapping |
| `getModulePageMapping()` | Gets the current mapping |
| `getModuleForPage(pageName)` | Returns the module name for a page name |
| `isModulePage(pageName)` | Checks if a page belongs to a module |
| `createPageResolver(options)` | Creates the page resolver for Inertia. Tries: 1) build-time glob, 2) dynamic loading via Vite manifest. Supports modules installed post-build |

### moduleTranslations.ts

| Function | Purpose |
|----------|---------|
| `loadAllModuleTranslations(i18n)` | Loads module translations available at build-time (via glob) and merges them into i18n messages |
| `loadModuleTranslationsFromProps(i18n, moduleTranslations)` | Loads module translations from Inertia props (runtime fallback for post-build modules) |
| `isModuleTranslationsLoaded(moduleName, locale)` | Checks if translations for a module/locale have already been loaded |

---

## 8. Module frontend system

Modules extend the GuildForge frontend through several mechanisms:

### Runtime loading

- **Initial page**: Inertia 3 embeds the page object in `<script data-page="app" type="application/json">`. `app.ts` reads it before mounting to set `modulePages`, `moduleTranslations` and the Cloudinary config.
- **Import map**: `<x-module-import-map>` serves the core's public frontend API (`resources/js/public-api.json`) to modules: the shared packages (`vue`, `pinia`, `vue-i18n`, `@inertiajs/vue3`, `@unhead/vue`, FullCalendar, through `vendor-exports/*`) and the public entries of `resources/js` (form and base UI components, `ModuleSlot`, composables, `@/contracts/cookieConsent`, utilities), so the page loads one instance of each. Module builds keep them external (`vite.module.config.ts`).

### ModuleSlot component

The `ModuleSlot` component (`components/layout/ModuleSlot.vue`) acts as an insertion point. It accepts a `name` prop of type `SlotPosition` and renders all module components registered for that position.

**Available positions**:
- **Layout**: `before-header`, `after-header`, `before-content`, `after-content`, `before-footer`, `after-footer`
- **Page-specific**: `event-detail-actions`, `game-table-registration`, `campaign-detail-actions`, `profile-sections`

### useModuleSlots composable

Reads slot registrations from Inertia shared props (`moduleSlots`). For each registration, resolves the module Vue component as an async component:

1. **Production**: always uses dynamic loading via module Vite manifest (`/build/modules/{module}/manifest.json`). Injects module CSS
2. **Development**: tries build-time glob (HMR) with the module stylesheet compiled from the sources (`attachModuleSourceStylesheet()`), fallback to dynamic loading

### Module page resolution

`resolveModulePage.ts` allows modules to register their own Inertia pages. The backend sends a prefix-to-module mapping, and the resolver tries to load the page:

1. **Development**: from the module's sources (`app.ts` globs `modules/*/resources/js/pages`, HMR), with the module stylesheet compiled from the sources
2. **Production**: always dynamic loading via the module's Vite manifest

### Module translation loading

`moduleTranslations.ts` merges module translations into the i18n instance:

1. **Development**: via `import.meta.glob` of `modules/*/resources/js/locales/{es,en}.ts` files
2. **Production**: from Inertia shared props (`moduleTranslations`), parsed by the backend from the installed module

### Production builds see no module sources

The three globs over `modules/*` (pages, slot components, translations) exist only in development. A production build loads every module through the same path whether or not it sees `src/modules` (the local `Dockerfile.prod` image builds them in, deployments do not), so the local production image behaves like the sites. `npm run verify:build` fails if the core build contains a module's sources; `Dockerfile.prod` runs it after building the core.

### Module profile tabs

Modules can register tabs on the profile page through the `profile-sections` slot. Each registration includes tab metadata (`ProfileTabMeta`): icon, translation key, badge and hierarchy. The `useProfileTabs` composable combines the base "account" tab with module tabs.

### Existing modules with frontend

| Module | Components | Pages | Types |
|--------|------------|-------|-------|
| `game-tables` | `StatusBadge`, `FormatBadge`, `RegistrationStatus`, `ContentWarningBadge`, `SafetyToolBadge`, `GameTableCard`, `GameTableCardSkeleton`, `GameTableFilters`, `FormTabs`, `GuestRegistrationModal`, `RegistrationButton`, `EventTablesLink`, `EventCreateTableButton`, `GameMasterSection`, `ProfileGameTablesSection`, `ProfileGameTablesFilters`, `ProfileParticipationCard`, `ProfileCreatedTableCard`, `ProfileCreatedTablesSection`, `ProfileCreatedCampaignCard`, `ProfileCreatedCampaignsSection` | `GameTables/Index`, `GameTables/Show`, `GameTables/Calendar`, `GameTables/Create`, `GameTables/Edit`, `GameTables/CreateNotEligible`, `GameTables/CancelRegistration`, `GameTables/MyTables`, `Campaigns/Index`, `Campaigns/Show`, `Campaigns/Create`, `Campaigns/Edit`, `Campaigns/CreateNotEligible`, `Campaigns/MyCampaigns` | `gametables.ts`, `registration.ts` |
| `tournaments` | `TournamentCard`, `TournamentList`, `TournamentStatusFilter`, `MyTournamentCard`, `EventTournamentSection`, `ProfileTournamentCard`, `ProfileTournamentsSection` | `Tournaments/Index`, `Tournaments/Show`, `Tournaments/Standings`, `Tournaments/Rounds`, `Tournaments/CheckIn`, `Tournaments/CancelRegistration`, `Tournaments/MyTournaments` | `tournaments.ts` |
| `event-registrations` | `RegistrationStatus`, `RegistrationForm`, `RegistrationButton`, `UserRegistrations` | -- | `registration.ts` |
| `cookie-consent` | `CookieBanner`, `CookieSettingsModal` | -- | `cookie-consent.ts` |
| `announcements` | `AnnouncementBanner`, `AnnouncementCard` | -- | `announcement.ts` |
| `venue-bookings` | `BookingStatusBadge`, `ResourceSelector`, `BookingForm`, `BookingCard`, `BookingDetailModal`, `BookingTooltip`, `BookingSlotPicker`, `BookingCalendar`, `ProfileBookingsSection` | `VenueBookings/Index`, `VenueBookings/MyBookings` | `bookings.ts`, `profile.ts` |

---

## 9. Internationalization

### Supported languages

| Language | Code | File |
|----------|------|------|
| Spanish | `es` | `src/resources/js/locales/es.ts` |
| English | `en` | `src/resources/js/locales/en.ts` |

### Translation file structure

The files export a `default` object with keys grouped by section:

```
common.*        -- Global text (home, events, calendar, articles, gallery, about us, common actions)
events.*        -- Events section (title, upcoming, past, date, location, prices)
articles.*      -- Articles section (title, subtitle, published on, by)
gallery.*       -- Gallery section (title, subtitle, photos, close, next, previous)
calendar.*      -- Calendar (title, today, view full, select event, loading, error)
home.*          -- Home page (subtitle, upcoming events, latest articles, featured gallery)
about.*         -- About us page (title, history, contact, location, activities, join)
auth.*          -- Authentication (login, registration, profile, verification, password recovery)
layout.*        -- Layout (branding, copyright, theme selector, menu)
search.*        -- Search (title, placeholder, results, no results, min. characters)
tags.*          -- Tags (filter, all)
errors.*        -- Error pages (not found, server error, forbidden)
maintenance.*   -- Maintenance page (title, default message)
eventRegistrations.* -- Event registration actions and states
a11y.*          -- Accessibility (skip to content, view event, view article, photo counter)
buttons.*       -- Buttons (close)
```

### Module translations

Each module can include its own translation files in `modules/{module}/resources/js/locales/{es,en}.ts`. They are merged into the global i18n instance both at build-time (glob) and at runtime (Inertia props). Modules with translations: `game-tables`, `tournaments`, `venue-bookings`.
