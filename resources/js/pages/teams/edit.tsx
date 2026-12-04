import { Form, Head, Link, router } from '@inertiajs/react';
import { ChevronDown, Mail, UserPlus, X } from 'lucide-react';
import { useState } from 'react';
import CancelInvitationModal from '@/components/cancel-invitation-modal';
import DeleteTeamModal from '@/components/delete-team-modal';
import InviteMemberModal from '@/components/invite-member-modal';
import RemoveMemberModal from '@/components/remove-member-modal';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Field, ZenInput, fieldClass } from '@/components/zen/form';
import { RoleBadge } from '@/components/zen/role';
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { timezoneLabel } from '@/features/posts/time';
import { useInitials } from '@/hooks/use-initials';
import SettingsLayout from '@/layouts/settings/layout';
import { cn } from '@/lib/utils';
import { timezone as saveTimezone, update } from '@/routes/teams';
import { update as updateMember } from '@/routes/teams/members';
import { index as webhooks } from '@/routes/webhooks';
import type {
    RoleOption,
    Team,
    TeamInvitation,
    TeamMember,
    TeamPermissions,
} from '@/types';

type Props = {
    team: Team;
    /** The IANA timezone posts are scheduled in. */
    timezone: string;
    /** Every timezone that can be picked; empty for who cannot change it. */
    timezones: string[];
    members: TeamMember[];
    invitations: TeamInvitation[];
    teamPermissions: TeamPermissions;
    availableRoles: RoleOption[];
};

export default function TeamEdit({
    team,
    timezone,
    timezones,
    members,
    invitations,
    teamPermissions: permissions,
    availableRoles,
}: Props) {
    const getInitials = useInitials();

    const [inviteDialogOpen, setInviteDialogOpen] = useState(false);
    const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
    const [removeMemberDialogOpen, setRemoveMemberDialogOpen] = useState(false);
    const [memberToRemove, setMemberToRemove] = useState<TeamMember | null>(
        null,
    );
    const [cancelInvitationDialogOpen, setCancelInvitationDialogOpen] =
        useState(false);
    const [invitationToCancel, setInvitationToCancel] =
        useState<TeamInvitation | null>(null);

    const canDelete = permissions.canDeleteTeam && !team.isPersonal;

    const [zone, setZone] = useState(timezone);
    // The timezone of this device, offered when the workspace is on another one.
    const [here] = useState(() => {
        try {
            return Intl.DateTimeFormat().resolvedOptions().timeZone;
        } catch {
            return '';
        }
    });

    const updateMemberRole = (member: TeamMember, newRole: string) => {
        if (newRole === member.role) {
            return;
        }

        router.visit(updateMember([team.slug, member.id]), {
            data: { role: newRole },
            preserveScroll: true,
        });
    };

    const confirmRemoveMember = (member: TeamMember) => {
        setMemberToRemove(member);
        setRemoveMemberDialogOpen(true);
    };

    const confirmCancelInvitation = (invitation: TeamInvitation) => {
        setInvitationToCancel(invitation);
        setCancelInvitationDialogOpen(true);
    };

    return (
        <SettingsLayout
            lead="Workspace"
            accent={team.name}
            description={
                permissions.canUpdateTeam
                    ? 'Its name, the people in it and what each of them can do.'
                    : 'The people in this workspace and what each of them can do.'
            }
        >
            <Head title={`${team.name} workspace`} />

            {permissions.canUpdateTeam && (
                <SettingsSection
                    title="Workspace name"
                    description="Shown in the menu and in invitation emails. Changing it also changes the address of this workspace."
                >
                    <Form
                        {...update.form(team.slug)}
                        options={{ preserveScroll: true }}
                        className="grid gap-5"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    label="Name"
                                    htmlFor="workspace-name"
                                    error={errors.name}
                                >
                                    <ZenInput
                                        id="workspace-name"
                                        name="name"
                                        data-test="team-name-input"
                                        defaultValue={team.name}
                                        aria-invalid={Boolean(errors.name)}
                                        required
                                    />
                                </Field>

                                <div>
                                    <Button
                                        size="lg"
                                        type="submit"
                                        data-test="team-save-button"
                                        disabled={processing}
                                    >
                                        Save name
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </SettingsSection>
            )}

            {permissions.canUpdateTeam && timezones.length > 0 && (
                <SettingsSection
                    title="Timezone"
                    description="Posts are scheduled in this timezone and the Plan calendar is drawn in it. Posts that already have a time keep their moment."
                >
                    <Form
                        {...saveTimezone.form(team.slug)}
                        options={{ preserveScroll: true }}
                        className="grid gap-5"
                    >
                        {({ errors, processing }) => (
                            <>
                                <Field
                                    label="Timezone"
                                    htmlFor="workspace-timezone"
                                    error={errors.timezone}
                                >
                                    <div className="relative">
                                        <select
                                            id="workspace-timezone"
                                            name="timezone"
                                            data-test="team-timezone-select"
                                            value={zone}
                                            onChange={(event) =>
                                                setZone(event.target.value)
                                            }
                                            aria-invalid={Boolean(
                                                errors.timezone,
                                            )}
                                            className={cn(
                                                fieldClass,
                                                'w-full appearance-none border pr-11 outline-none',
                                            )}
                                        >
                                            {timezones.map((name) => (
                                                <option key={name} value={name}>
                                                    {timezoneLabel(name)}
                                                </option>
                                            ))}
                                        </select>
                                        <ChevronDown className="pointer-events-none absolute top-1/2 right-4 size-4 -translate-y-1/2 text-muted-foreground" />
                                    </div>
                                </Field>

                                <div className="flex flex-wrap items-center gap-3">
                                    <Button
                                        size="lg"
                                        type="submit"
                                        data-test="team-timezone-save"
                                        disabled={
                                            processing || zone === timezone
                                        }
                                    >
                                        Save timezone
                                    </Button>
                                    {here !== zone &&
                                        timezones.includes(here) && (
                                            <Button
                                                size="lg"
                                                type="button"
                                                variant="ghost"
                                                data-test="team-timezone-here"
                                                onClick={() => setZone(here)}
                                            >
                                                Use {here}
                                            </Button>
                                        )}
                                </div>
                            </>
                        )}
                    </Form>
                </SettingsSection>
            )}

            <SettingsSection
                title="Members"
                description={`${members.length} ${members.length === 1 ? 'person' : 'people'} in this workspace.`}
                action={
                    permissions.canCreateInvitation && (
                        <Button
                            data-test="invite-member-button"
                            onClick={() => setInviteDialogOpen(true)}
                        >
                            <UserPlus /> Invite
                        </Button>
                    )
                }
            >
                <div className="grid gap-2">
                    {members.map((member) => {
                        const editable =
                            member.role !== 'owner' &&
                            permissions.canUpdateMember &&
                            availableRoles.length > 0;
                        const removable =
                            member.role !== 'owner' &&
                            permissions.canRemoveMember;

                        return (
                            <SettingsRow key={member.id} data-test="member-row">
                                <div className="flex min-w-0 items-center gap-3.5">
                                    <Avatar className="size-11">
                                        {member.avatar ? (
                                            <AvatarImage
                                                src={member.avatar}
                                                alt=""
                                            />
                                        ) : null}
                                        <AvatarFallback className="bg-background text-sm font-semibold">
                                            {getInitials(member.name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="min-w-0">
                                        <p className="truncate text-base font-semibold">
                                            {member.name}
                                        </p>
                                        <p className="truncate text-sm text-muted-foreground">
                                            {member.email}
                                        </p>
                                    </div>
                                </div>

                                <div className="flex items-center gap-2">
                                    {editable ? (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    data-test="member-role-trigger"
                                                    aria-label={`Change role of ${member.name}, now ${member.role_label}`}
                                                >
                                                    {member.role_label}
                                                    <ChevronDown className="opacity-60" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent
                                                align="end"
                                                className="w-[19rem] max-w-[calc(100vw-2rem)] rounded-[20px] border-white/10 p-2"
                                            >
                                                {availableRoles.map((role) => (
                                                    <DropdownMenuItem
                                                        key={role.value}
                                                        data-test="member-role-option"
                                                        className="cursor-pointer flex-col items-start gap-0.5 rounded-xl px-3 py-2.5"
                                                        onSelect={() =>
                                                            updateMemberRole(
                                                                member,
                                                                role.value,
                                                            )
                                                        }
                                                    >
                                                        <span className="text-[15px] font-semibold">
                                                            {role.label}
                                                            {role.value ===
                                                                member.role &&
                                                                ' (current)'}
                                                        </span>
                                                        <span className="text-sm text-muted-foreground">
                                                            {role.description}
                                                        </span>
                                                    </DropdownMenuItem>
                                                ))}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    ) : (
                                        <RoleBadge
                                            role={member.role}
                                            label={member.role_label}
                                        />
                                    )}

                                    {removable && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            data-test="member-remove-button"
                                            aria-label={`Remove ${member.name}`}
                                            className="text-muted-foreground hover:text-bad"
                                            onClick={() =>
                                                confirmRemoveMember(member)
                                            }
                                        >
                                            <X />
                                        </Button>
                                    )}
                                </div>
                            </SettingsRow>
                        );
                    })}
                </div>
            </SettingsSection>

            {invitations.length > 0 && (
                <SettingsSection
                    title="Pending invitations"
                    description="Sent, but not accepted yet."
                >
                    <div className="grid gap-2">
                        {invitations.map((invitation) => (
                            <SettingsRow
                                key={invitation.id}
                                data-test="invitation-row"
                            >
                                <div className="flex min-w-0 items-center gap-3.5">
                                    <div className="grid size-11 shrink-0 place-items-center rounded-full bg-background">
                                        <Mail className="size-5 text-muted-foreground" />
                                    </div>
                                    <p className="truncate text-base font-semibold">
                                        {invitation.email}
                                    </p>
                                </div>

                                <div className="flex items-center gap-2">
                                    <RoleBadge
                                        role={invitation.role}
                                        label={invitation.role_label}
                                    />
                                    {permissions.canCancelInvitation && (
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            data-test="invitation-cancel-button"
                                            aria-label={`Cancel invitation for ${invitation.email}`}
                                            className="text-muted-foreground hover:text-bad"
                                            onClick={() =>
                                                confirmCancelInvitation(
                                                    invitation,
                                                )
                                            }
                                        >
                                            <X />
                                        </Button>
                                    )}
                                </div>
                            </SettingsRow>
                        ))}
                    </div>
                </SettingsSection>
            )}

            {/* Owners and admins: the same people who may change the workspace. The server checks again. */}
            {permissions.canUpdateTeam && (
                <SettingsSection
                    title="Webhooks"
                    description="Send a signed request to your own server when a post goes out, a post fails or a channel needs attention."
                    action={
                        <Button asChild variant="secondary">
                            <Link
                                href={webhooks(team.slug)}
                                data-test="manage-webhooks-link"
                            >
                                Manage webhooks
                            </Link>
                        </Button>
                    }
                />
            )}

            {canDelete && (
                <SettingsSection
                    tone="danger"
                    title="Delete workspace"
                    description="Deletes this workspace for everyone in it. This cannot be undone."
                    action={
                        <Button
                            variant="destructive"
                            data-test="delete-team-button"
                            onClick={() => setDeleteDialogOpen(true)}
                        >
                            Delete workspace
                        </Button>
                    }
                />
            )}

            {permissions.canCreateInvitation && (
                <InviteMemberModal
                    team={team}
                    availableRoles={availableRoles}
                    open={inviteDialogOpen}
                    onOpenChange={setInviteDialogOpen}
                />
            )}

            <RemoveMemberModal
                team={team}
                member={memberToRemove}
                open={removeMemberDialogOpen}
                onOpenChange={setRemoveMemberDialogOpen}
            />

            <CancelInvitationModal
                team={team}
                invitation={invitationToCancel}
                open={cancelInvitationDialogOpen}
                onOpenChange={setCancelInvitationDialogOpen}
            />

            {canDelete && (
                <DeleteTeamModal
                    team={team}
                    open={deleteDialogOpen}
                    onOpenChange={setDeleteDialogOpen}
                />
            )}
        </SettingsLayout>
    );
}
