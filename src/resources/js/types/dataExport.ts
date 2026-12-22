/** A copy of the account's data ready to download (core#1058). Instants are ISO 8601. */
export interface DataExportCopy {
    /** Signed address; only works for the account that asked for it, signed in. */
    url: string;
    readyAt: string | null;
    expiresAt: string | null;
    /** Names of the modules the copy leaves out. */
    missingModules: string[];
    /** Names of the modules that did not say what they keep: something may be missing. */
    undeclaredModules: string[];
}

/** Page prop `dataExport` of «Ajustes de la cuenta» (core#1058); null hides the card. */
export interface DataExportProps {
    /** How the last request went; null when there is none. */
    status: 'pending' | 'ready' | 'failed' | 'withdrawn' | null;
    /** The last copy was ready, but its file is gone from the server. */
    fileGone: boolean;
    requestedAt: string | null;
    /** When another copy may be asked for; null when it may be now. */
    availableAt: string | null;
    /** May be an earlier one while the last is being prepared. */
    copy: DataExportCopy | null;
    /** Names of the modules a copy asked for now would leave out. */
    missingModules: string[];
    /** Names of the modules that do not say now what they keep. */
    undeclaredModules: string[];
}
