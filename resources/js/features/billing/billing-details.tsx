import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Field, ZenInput } from '@/components/zen/form';
import { SettingsSection } from '@/components/zen/settings-section';
import type { BillingDetails as Details } from '@/features/billing/types';
import { details as detailsRoute } from '@/routes/billing';

type Props = {
    workspace: string;
    canManage: boolean;
    details: Details;
    taxLabel: string;
};

const fields: {
    name: keyof Details;
    label: string;
    autoComplete?: string;
    placeholder?: string;
    wide?: boolean;
}[] = [
    {
        name: 'legal_name',
        label: 'Company or full name',
        autoComplete: 'organization',
        wide: true,
    },
    { name: 'email', label: 'Billing email', autoComplete: 'email' },
    { name: 'tax_id', label: 'Tax number' },
    {
        name: 'address_line1',
        label: 'Address',
        autoComplete: 'address-line1',
        wide: true,
    },
    {
        name: 'address_line2',
        label: 'Address, line 2',
        autoComplete: 'address-line2',
        wide: true,
    },
    { name: 'postcode', label: 'Postcode', autoComplete: 'postal-code' },
    { name: 'city', label: 'City', autoComplete: 'address-level2' },
    { name: 'state', label: 'State', autoComplete: 'address-level1' },
    {
        name: 'country',
        label: 'Country code',
        autoComplete: 'country',
        placeholder: 'MY',
    },
];

/** Who invoices are made out to. Printed on every invoice from now on. */
export function BillingDetails({
    workspace,
    canManage,
    details,
    taxLabel,
}: Props) {
    const form = useForm<Record<keyof Details, string>>({
        legal_name: details.legal_name ?? '',
        email: details.email ?? '',
        address_line1: details.address_line1 ?? '',
        address_line2: details.address_line2 ?? '',
        city: details.city ?? '',
        state: details.state ?? '',
        postcode: details.postcode ?? '',
        country: details.country ?? '',
        tax_id: details.tax_id ?? '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.patch(detailsRoute(workspace).url, { preserveScroll: true });
    };

    return (
        <SettingsSection
            title="Billing details"
            description={`Printed on your invoices. The country decides whether ${taxLabel} is added. Invoices already issued stay as they are.`}
        >
            <form
                onSubmit={submit}
                className="grid gap-5 sm:grid-cols-2"
                data-test="billing-details"
            >
                {fields.map((field) => (
                    <div
                        key={field.name}
                        className={field.wide ? 'sm:col-span-2' : undefined}
                    >
                        <Field
                            label={field.label}
                            htmlFor={`billing-${field.name}`}
                            error={form.errors[field.name]}
                        >
                            <ZenInput
                                id={`billing-${field.name}`}
                                name={field.name}
                                type={field.name === 'email' ? 'email' : 'text'}
                                value={form.data[field.name]}
                                onChange={(event) =>
                                    form.setData(
                                        field.name,
                                        field.name === 'country'
                                            ? event.target.value.toUpperCase()
                                            : event.target.value,
                                    )
                                }
                                autoComplete={field.autoComplete}
                                placeholder={field.placeholder}
                                maxLength={field.name === 'country' ? 2 : 255}
                                aria-invalid={Boolean(form.errors[field.name])}
                                disabled={!canManage}
                            />
                        </Field>
                    </div>
                ))}

                {canManage && (
                    <div className="sm:col-span-2">
                        <Button
                            type="submit"
                            data-test="billing-details-save"
                            disabled={form.processing || !form.isDirty}
                        >
                            Save details
                        </Button>
                    </div>
                )}
            </form>
        </SettingsSection>
    );
}
