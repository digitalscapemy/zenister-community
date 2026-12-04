import { Download, ExternalLink, FileText } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { day, money } from '@/features/billing/format';
import type { BillingInvoice } from '@/features/billing/types';
import { cn } from '@/lib/utils';

const statusClass: Record<BillingInvoice['status'], string> = {
    draft: 'text-muted-foreground',
    open: 'text-warn',
    paid: 'text-ok',
    void: 'text-muted-foreground',
    uncollectible: 'text-bad',
    refunded: 'text-muted-foreground',
};

/** Every invoice issued to the workspace, newest first. */
export function InvoiceList({
    invoices,
    taxLabel,
}: {
    invoices: BillingInvoice[];
    taxLabel: string;
}) {
    return (
        <SettingsSection
            title="Invoices"
            description={
                invoices.length === 0
                    ? 'Invoices appear here after your first payment.'
                    : 'Open an invoice to read it. PDF opens it with the print window, where "Save as PDF" gives you the file.'
            }
        >
            {invoices.length > 0 && (
                <div className="grid gap-2">
                    {invoices.map((invoice) => (
                        <SettingsRow
                            key={invoice.id}
                            data-test="billing-invoice"
                            data-status={invoice.status}
                        >
                            <div className="min-w-0">
                                <p className="font-mono text-[15px] font-semibold">
                                    {invoice.number}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {day(invoice.issued_at)}
                                    {invoice.tax_minor > 0 &&
                                        `, ${taxLabel} ${money(invoice.tax_minor, invoice.currency)}`}
                                </p>
                            </div>
                            <div className="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2">
                                <span
                                    className={cn(
                                        'text-sm font-semibold',
                                        statusClass[invoice.status],
                                    )}
                                >
                                    {invoice.status_label}
                                </span>
                                <span className="font-mono text-[15px] font-semibold">
                                    {money(
                                        invoice.total_minor,
                                        invoice.currency,
                                    )}
                                </span>
                                <Button asChild variant="secondary" size="sm">
                                    <a
                                        href={invoice.url}
                                        target="_blank"
                                        rel="noreferrer"
                                        data-test="billing-invoice-open"
                                    >
                                        <FileText /> Open
                                    </a>
                                </Button>
                                <Button asChild variant="secondary" size="sm">
                                    <a
                                        href={invoice.pdf_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        data-test="billing-invoice-pdf"
                                        aria-label={`Save invoice ${invoice.number} as PDF`}
                                    >
                                        <Download /> PDF
                                    </a>
                                </Button>
                                {invoice.hosted_url && (
                                    <Button asChild variant="ghost" size="sm">
                                        <a
                                            href={invoice.hosted_url}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            <ExternalLink /> Stripe
                                        </a>
                                    </Button>
                                )}
                            </div>
                        </SettingsRow>
                    ))}
                </div>
            )}
        </SettingsSection>
    );
}
