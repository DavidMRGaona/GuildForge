/** What the site keeps once the account is deleted: the reason says whether a law makes it. */
export interface RetainedData {
    label: string;
    /** Calendar day (`YYYY-MM-DD`) as if it were erased today, which the reason explains. Null: no end date. */
    until: string | null;
    /** The day is only the earliest one: nobody can say yet when it will be (core#1165). */
    atLeast: boolean;
    /** Only a part stays, because nobody can tell whose it is: the rest goes (core#1381). */
    restErased: boolean;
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
    /** Modules uninstalled without deleting their data, which would stay. */
    uninstalledModules: string[];
    /** A member of the association, or it could not be told: this does not end the membership. */
    associationMember: boolean;
}

export interface AccountDeletionResult {
    dueAt: string;
    /** False when the mail with the link to cancel it could not be sent. */
    mailed: boolean;
}
