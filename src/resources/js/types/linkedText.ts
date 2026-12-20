/**
 * A piece of a plain text people wrote, cut on the server by `App\Domain\Text\LinkedPlainText`: a
 * link when `href` is set (only http/https addresses), text otherwise. Always drawn as text.
 */
export interface LinkedTextSegment {
    text: string;
    href: string | null;
}

/** The lines of such a text in order; a blank line is an empty list. */
export type LinkedTextLines = LinkedTextSegment[][];
