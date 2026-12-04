const day = new Intl.DateTimeFormat(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
});

/** "25 Nov 2026", in the reader's own locale. */
export function formatDay(iso: string | null): string {
    return iso ? day.format(new Date(iso)) : '';
}

/** How long ago a key was last used, in words. */
export function lastUsed(iso: string | null): string {
    if (!iso) {
        return 'Never used';
    }

    const minutes = Math.round((Date.now() - new Date(iso).getTime()) / 60000);

    if (minutes < 2) {
        return 'Used just now';
    }

    if (minutes < 60) {
        return `Used ${minutes} minutes ago`;
    }

    if (minutes < 60 * 24) {
        const hours = Math.round(minutes / 60);

        return `Used ${hours} ${hours === 1 ? 'hour' : 'hours'} ago`;
    }

    return `Last used ${formatDay(iso)}`;
}
