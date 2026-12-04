import { Form } from '@inertiajs/react';
import type { ReactNode } from 'react';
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
    DialogTrigger,
} from '@/components/ui/dialog';
import { Field, ZenInput } from '@/components/zen/form';
import { store } from '@/routes/teams';

type Props = {
    /** A button that opens the dialog. Leave out when you control `open` yourself. */
    children?: ReactNode;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
};

/** "Create workspace" dialog. Works with its own trigger, or controlled from outside. */
export default function CreateTeamModal({
    children,
    open: controlledOpen,
    onOpenChange,
}: Props) {
    const [ownOpen, setOwnOpen] = useState(false);
    const open = controlledOpen ?? ownOpen;
    const setOpen = onOpenChange ?? setOwnOpen;

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            {children && <DialogTrigger asChild>{children}</DialogTrigger>}
            <DialogContent>
                <Form
                    key={String(open)}
                    {...store.form()}
                    className="grid gap-6"
                    onSuccess={() => setOpen(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>Create a workspace</DialogTitle>
                                <DialogDescription>
                                    A workspace keeps one brand's channels,
                                    posts and people together.
                                </DialogDescription>
                            </DialogHeader>

                            <Field
                                label="Workspace name"
                                htmlFor="create-workspace-name"
                                error={errors.name}
                            >
                                <ZenInput
                                    id="create-workspace-name"
                                    name="name"
                                    data-test="create-team-name"
                                    placeholder="Kopi Tanjung"
                                    aria-invalid={Boolean(errors.name)}
                                    required
                                    autoFocus
                                />
                            </Field>

                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button variant="secondary">Cancel</Button>
                                </DialogClose>

                                <Button
                                    type="submit"
                                    data-test="create-team-submit"
                                    disabled={processing}
                                >
                                    Create workspace
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
