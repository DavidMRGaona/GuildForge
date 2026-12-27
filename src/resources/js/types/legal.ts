export interface LegalPageProps {
    title: string;
    content: string;
    /** The language of the text when it is not the site's: the assembled privacy policy is only in Spanish */
    language: string | null;
    lastUpdated: string | null;
}
