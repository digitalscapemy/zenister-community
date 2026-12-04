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
import { Field, FieldError, ZenInput } from '@/components/zen/form';
import { RolePicker } from '@/components/zen/role';
import { store as storeInvitation } from '@/routes/teams/invitations';
import type { RoleOption, Team } from '@/types';

type Props = {
    team: Team;
    availableRoles: RoleOption[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

/** The role a new invitation starts on: Editor when the inviter may grant it. */
function defaultRole(roles: RoleOption[]): RoleOption['value'] {
    return (
        roles.find((role) => role.value === 'editor')?.value ??
        roles[0]?.value ??
        'viewer'
    );
}

export default function InviteMemberModal({
    team,
    availableRoles,
    open,
    onOpenChange,
}: Props) {
    const [inviteRole, setInviteRole] = useState(() =>
        defaultRole(availableRoles),
    );

    const handleOpenChange = (nextOpen: boolean) => {
        onOpenChange(nextOpen);

        if (!nextOpen) {
            setInviteRole(defaultRole(availableRoles));
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent>
                <Form
                    key={String(open)}
                    {...storeInvitation.form(team.slug)}
                    className="grid gap-6"
                    onSuccess={() => onOpenChange(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>Invite someone</DialogTitle>
                                <DialogDescription>
                                    They get an email with a link to join{' '}
                                    {team.name}.
                                </DialogDescription>
                            </DialogHeader>

                            <Field
                                label="Email address"
                                htmlFor="invite-email"
                                error={errors.email}
                            >
                                <ZenInput
                                    id="invite-email"
                                    name="email"
                                    type="email"
                                    data-test="invite-email"
                                    placeholder="colleague@example.com"
                                    aria-invalid={Boolean(errors.email)}
                                    required
                                />
                            </Field>

                            <div className="grid gap-2">
                                <p
                                    id="invite-role-label"
                                    className="text-[15px] font-medium"
                                >
                                    Role
                                </p>
                                <input
                                    type="hidden"
                                    name="role"
                                    value={inviteRole}
                                />
                                <RolePicker
                                    labelledBy="invite-role-label"
                                    roles={availableRoles}
                                    value={inviteRole}
                                    onChange={setInviteRole}
                                />
                                <FieldError message={errors.role} />
                            </div>

                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button variant="secondary">Cancel</Button>
                                </DialogClose>

                                <Button
                                    type="submit"
                                    data-test="invite-submit"
                                    disabled={processing}
                                >
                                    Send invitation
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
