/** What the law makes the site keep once the account is deleted. */
export interface RetainedData {
    label: string;
    /** Calendar day (`YYYY-MM-DD`), counted as if it were erased today. */
    until: string | null;
    reason: string | null;
}

/** What deleting the account would mean now (`POST /perfil/baja/previa`, core#1057). */
export interface AccountDeletionPreview {
    /** ISO instant its data would go; until then it can be cancelled from the mail. */
    dueAt: string;
    retained: RetainedData[];
    /** Installed modules not running now: their data would stay. */
    inactiveModules: string[];
    /** Running modules that do not say what they keep: some of their data may stay. */
    undeclaredModules: string[];
    /** A member of the association, or it could not be told: this does not end the membership. */
    associationMember: boolean;
}

export interface AccountDeletionResult {
    dueAt: string;
    /** False when the mail with the link to cancel it could not be sent. */
    mailed: boolean;
}
