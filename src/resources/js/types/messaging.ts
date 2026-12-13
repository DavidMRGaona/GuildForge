import type { PaginatedResponse } from '@/types';

/**
 * Private messages (core#902). Everything here comes from the server already decided for the
 * person viewing: names, links and refusals. Nobody's id or email ever reaches the browser.
 */

/** Somebody in a conversation, as the viewer may see them. */
export interface MessagingPerson {
    /** Public name, or «Una cuenta eliminada» for an erased account (already translated). */
    name: string;
    /** Absolute https URL of the avatar, or null for the initials. */
    avatarUrl: string | null;
    /** Profile address (`/miembros/<handle>`): what the forms send to name people. */
    handle: string | null;
    /** Their public profile, when the viewer may open it. */
    profileUrl: string | null;
    erased: boolean;
}

/** A piece of a line of a message: text, or a link (only http/https). Never HTML. */
export interface MessageSegment {
    text: string;
    href: string | null;
}

export type MessageEntryKind = 'message' | 'added' | 'left' | 'closed';

export type MessageEntryState = 'shown' | 'deleted' | 'hidden';

/** One entry of a conversation: a message, or a note (somebody joined or left, it closed). */
export interface MessageEntry {
    id: string;
    /** Position in the conversation, from 1: the thread pages and marks read by it. */
    number: number;
    kind: MessageEntryKind;
    state: MessageEntryState;
    /** Written by the viewer. */
    mine: boolean;
    author: MessagingPerson | null;
    /** Who joined or left, for the notes. */
    subject: MessagingPerson | null;
    /** The text cut into lines and segments on the server; empty unless shown. */
    lines: MessageSegment[][];
    /** ISO 8601 instant. */
    createdAt: string | null;
    canDelete: boolean;
    /** The party a message signs as («La dirección de la campaña», core#905); null when an account signs */
    party?: string | null;
    /** Who of the party wrote it: only the other members of that party get it */
    writtenBy?: MessagingPerson | null;
    /** «Denunciar» (core#906): somebody else's message, shown, not reported yet by the reader */
    canReport?: boolean;
    /** Why the moderation hid it: only its author gets it */
    hiddenReason?: string | null;
}

/** Why a reader reports a private message (core#906). */
export type MessageReportReason = 'spam' | 'offensive' | 'harassment' | 'personal_data' | 'other';

/** What a thread needs to draw itself and talk to the server (public API from core#905). */
export interface ThreadHandle {
    conversationId: string;
    /** The latest entries, oldest first. */
    entries: MessageEntry[];
    hasOlder: boolean;
    lastNumber: number;
    canWrite: boolean;
    /** Why the viewer cannot write, already translated; null when they can. */
    refusal: string | null;
    /** Longest message, counted in code points. */
    maxLength: number;
    /** The conversation's real-time channel (core#907); null with real time off. */
    channel?: string | null;
}

/**
 * The conversation about a module's thing, for one viewer (core#905): what a module page passes to
 * the public `ConversationThread.vue` (`ConversationViewInterface::forContext()` on the server).
 */
export interface ConversationHandle {
    /** Null while nobody has written: the first message opens it */
    conversationId: string | null;
    contextType: string;
    contextId: string;
    /** How the viewer signs: their public name or the party's label */
    signature: string;
    canWrite: boolean;
    /** Why not, already translated */
    refusal: string | null;
    maxLength: number;
    /** Messages left before the module's limit; null for no limit */
    remaining: number | null;
    /** Messages of the other side the viewer has not read */
    unread: number;
    /** The conversation's real-time channel (core#907); null with real time off or no conversation yet */
    channel?: string | null;
}

/** The answer of `GET /mensajes/{id}/entradas`. */
export interface ThreadEntriesPage {
    entries: MessageEntry[];
    hasOlder: boolean;
    lastNumber: number;
}

export type ConversationKind = 'free' | 'context';

export type ConversationPreviewState = MessageEntryState | 'none';

/** One row of «Mensajes». */
export interface ConversationSummary {
    id: string;
    kind: ConversationKind;
    title: string | null;
    /** Public names of the others, the first few. */
    people: string[];
    /** How many others are not named in `people`. */
    morePeople: number;
    /** The last message, on one line. */
    preview: string | null;
    previewState: ConversationPreviewState;
    previewMine: boolean;
    lastActivityAt: string | null;
    unread: boolean;
    url: string;
    /** The kind of thing a module's conversation is about («Solicitud de campaña», core#905) */
    contextLabel?: string | null;
}

/** Shared prop of every page: null hides the envelope. */
export interface MessagingSharedProps {
    /** Conversations with messages of others the person has not read. */
    unread: number;
    /** The account's inbox channel while real time is on (core#907); null otherwise. */
    channel?: string | null;
}

/** Props of `Messaging/Index`. */
export interface MessagingIndexPageProps {
    filter: 'all' | 'unread';
    conversations: PaginatedResponse<ConversationSummary>;
    canStart: boolean;
}

export type MessagingStartRefusal = 'off' | 'members_only' | 'no_public_name' | 'barred';

/** Props of `Messaging/Create`. */
export interface MessagingCreatePageProps {
    refusal: MessagingStartRefusal | null;
    /** The refusal said for the person, already translated. */
    refusalMessage: string | null;
    /** Somebody chosen through `?para=<handle>`, when they may be written to. */
    preselected: MessagingPerson | null;
    /** Free conversations the person may still open today. */
    startsLeft: number;
    limits: {
        /** Others who may be named (the opener not counted). */
        people: number;
        title: number;
        body: number;
    };
}

/** The conversation of `Messaging/Show`. */
export interface MessagingConversation {
    id: string;
    kind: ConversationKind;
    title: string | null;
    others: MessagingPerson[];
    canManagePeople: boolean;
    /** The kind of thing a module's conversation is about («Solicitud de campaña», core#905) */
    contextLabel?: string | null;
    /** The thing's page for this reader */
    contextUrl?: string | null;
    /** Why the module closed it («La solicitud se aceptó») */
    closedReason?: string | null;
}

/** Props of `Messaging/Show`. */
export interface MessagingShowPageProps {
    conversation: MessagingConversation;
    thread: ThreadHandle;
    canAddPeople: boolean;
    /** People that can still be added before the conversation is full */
    roomLeft: number;
    /**
     * «Bloquear a …» (core#903): a free conversation between two whose other person the viewer
     * has not blocked yet.
     */
    canBlock: boolean;
    /** «Silenciar» (core#904): a free conversation, whose notices the viewer may mute */
    canMute: boolean;
    /** The viewer muted the conversation's notices */
    muted: boolean;
}

/** «Quién puede escribirme» (core#903): who may open a free conversation with the person. */
export type WhoCanWrite = 'anyone' | 'association_members' | 'nobody';

/** Who the site lets open free conversations at all (panel setting, `off` by default). */
export type MessagingOpenTo = 'off' | 'public_names' | 'association_members';

/** Somebody the person blocked, as the «Mensajes» tab of `/perfil` lists them. */
export interface BlockedPerson {
    name: string;
    avatarUrl: string | null;
    /** Opaque key the unblock route takes; never an account id. */
    key: string;
}

/** The `messagingSettings` prop of `/perfil`: null hides the tab (while impersonating). */
export interface MessagingSettingsProps {
    whoCanWrite: WhoCanWrite;
    siteOpenTo: MessagingOpenTo;
    blocked: BlockedPerson[];
}
