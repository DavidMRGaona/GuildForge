import { csrfHeaders } from '@/utils/csrf';

/**
 * JSON requests of private messages (core#902): the thread, the people search and the counter
 * talk to the server with fetch, never Inertia, so a page is never visited for them.
 */
export interface MessagingAnswer<T> {
    ok: boolean;
    status: number;
    data: T | null;
    /** The first error of `field` in a 422, else the answer's `message`, else null. */
    errorFor: (field: string) => string | null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function firstError(body: unknown, field: string): string | null {
    if (!isRecord(body)) {
        return null;
    }
    const errors = body.errors;
    if (isRecord(errors)) {
        const list = errors[field];
        if (Array.isArray(list) && typeof list[0] === 'string') {
            return list[0];
        }
    }

    return typeof body.message === 'string' && body.message !== '' ? body.message : null;
}

export async function messagingRequest<T>(
    url: string,
    method: 'GET' | 'POST' | 'DELETE' = 'GET',
    payload?: Record<string, unknown>
): Promise<MessagingAnswer<T>> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    if (method !== 'GET') {
        Object.assign(headers, csrfHeaders());
    }
    if (payload !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    try {
        const response = await fetch(url, {
            method,
            headers,
            credentials: 'same-origin',
            body: payload === undefined ? null : JSON.stringify(payload),
        });
        const body: unknown =
            response.status === 204 ? null : await response.json().catch(() => null);

        return {
            ok: response.ok,
            status: response.status,
            data: response.ok ? (body as T | null) : null,
            errorFor: (field: string) => (response.ok ? null : firstError(body, field)),
        };
    } catch {
        return { ok: false, status: 0, data: null, errorFor: () => null };
    }
}
