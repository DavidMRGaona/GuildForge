/** What the registration form tells about the data it asks for (core#1308) */
export interface RegistrationPrivacyNotice {
    controller: string;
    email: string | null;
    /** An unpublished policy answers 404, so it is not linked */
    policyPublished: boolean;
}
