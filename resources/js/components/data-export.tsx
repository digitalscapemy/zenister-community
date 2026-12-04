import { Form } from '@inertiajs/react';
import DataExportController from '@/actions/App/Http/Controllers/Settings/DataExportController';
import { Button } from '@/components/ui/button';
import { StatusNote } from '@/components/zen/form';
import { SettingsSection } from '@/components/zen/settings-section';

export type DataExportSummary = {
    status: 'pending' | 'ready' | 'failed' | 'expired' | null;
    requested_at: string | null;
    expires_at: string | null;
    size_bytes: number | null;
    /** Signed and short-lived; only there while the archive can be downloaded. */
    download_url: string | null;
    can_request: boolean;
    next_request_at: string | null;
};

const day = new Intl.DateTimeFormat('en', { dateStyle: 'medium' });
const moment = new Intl.DateTimeFormat('en', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

function megabytes(bytes: number | null): string {
    if (bytes === null) {
        return '';
    }

    return bytes < 1024 * 1024
        ? `${Math.max(1, Math.round(bytes / 1024))} KB`
        : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Settings, Profile, "Your data": ask for a copy of your data and download it. */
export default function DataExport({
    summary,
}: {
    summary: DataExportSummary;
}) {
    return (
        <SettingsSection
            title="Your data"
            description="Download a copy of your account and of the workspaces you own, as a zip of JSON files. Passwords, tokens and messages other people wrote to your channels are not in it."
            action={
                <Form
                    {...DataExportController.store.form()}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            variant="secondary"
                            disabled={processing || !summary.can_request}
                            data-test="request-data-export-button"
                        >
                            Request export
                        </Button>
                    )}
                </Form>
            }
        >
            {summary.status === 'pending' && (
                <StatusNote>
                    We are preparing your export. You will get an email when it
                    is ready.
                </StatusNote>
            )}

            {summary.status === 'ready' && summary.download_url && (
                <div className="flex flex-wrap items-center gap-4">
                    <Button asChild size="lg">
                        <a
                            href={summary.download_url}
                            data-test="download-data-export-link"
                        >
                            Download export
                            {summary.size_bytes !== null &&
                                ` (${megabytes(summary.size_bytes)})`}
                        </a>
                    </Button>
                    {summary.expires_at && (
                        <span className="text-sm text-muted-foreground">
                            Available until{' '}
                            {day.format(new Date(summary.expires_at))}
                        </span>
                    )}
                </div>
            )}

            {summary.status === 'failed' && (
                <p role="alert" className="text-[15px] text-bad">
                    The last export could not be made. Request it again.
                </p>
            )}

            {summary.status === 'expired' && (
                <p className="text-[15px] text-muted-foreground">
                    Your last export has been removed. Request a new one when
                    you need it.
                </p>
            )}

            {!summary.can_request &&
                summary.status !== 'pending' &&
                summary.next_request_at && (
                    <p className="text-sm text-muted-foreground">
                        You can request another export after{' '}
                        {moment.format(new Date(summary.next_request_at))}.
                    </p>
                )}
        </SettingsSection>
    );
}
