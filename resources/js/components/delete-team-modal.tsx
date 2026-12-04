import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, ZenInput } from '@/components/zen/form';
import { destroy } from '@/routes/teams';
import type { Team } from '@/types';

type Props = {
    team: Team;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export default function DeleteTeamModal({ team, open, onOpenChange }: Props) {
    const [confirmationName, setConfirmationName] = useState('');

    const canDeleteTeam = confirmationName === team.name;

    const handleOpenChange = (nextOpen: boolean) => {
        onOpenChange(nextOpen);

        if (!nextOpen) {
            setConfirmationName('');
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent>
                <Form
                    key={String(open)}
                    {...destroy.form(team.slug)}
                    className="grid gap-6"
                    onSuccess={() => handleOpenChange(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    Delete this workspace?
                                </DialogTitle>
                                <DialogDescription>
                                    This permanently deletes{' '}
                                    <strong className="text-foreground">
                                        {team.name}
                                    </strong>{' '}
                                    for everyone in it. It cannot be undone.
                                </DialogDescription>
                            </DialogHeader>

                            <Field
                                label={`Type "${team.name}" to confirm`}
                                htmlFor="confirmation-name"
                                error={errors.name}
                            >
                                <ZenInput
                                    id="confirmation-name"
                                    name="name"
                                    data-test="delete-team-name"
                                    value={confirmationName}
                                    onChange={(event) =>
                                        setConfirmationName(event.target.value)
                                    }
                                    placeholder="Workspace name"
                                    autoComplete="off"
                                    aria-invalid={Boolean(errors.name)}
                                />
                            </Field>

                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button variant="secondary">
                                        Keep workspace
                                    </Button>
                                </DialogClose>

                                <Button
                                    variant="destructive"
                                    type="submit"
                                    data-test="delete-team-confirm"
                                    disabled={!canDeleteTeam || processing}
                                >
                                    Delete workspace
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
