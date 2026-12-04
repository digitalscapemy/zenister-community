import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight, LogOut, Plus } from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import CreateTeamModal from '@/components/create-team-modal';
import LeaveTeamModal from '@/components/leave-team-modal';
import { Button } from '@/components/ui/button';
import { WorkspaceTile } from '@/components/zen/account-menu';
import { Panel } from '@/components/zen/panel';
import { RoleBadge } from '@/components/zen/role';
import SettingsLayout from '@/layouts/settings/layout';
import { fadeUp, stagger } from '@/lib/motion';
import { show as billing } from '@/routes/billing';
import { edit } from '@/routes/teams';
import type { Team } from '@/types';

type Props = {
    teams: Team[];
};

export default function TeamsIndex({ teams }: Props) {
    const { auth, currentTeam } = usePage().props;
    const [leaveTeamDialogOpen, setLeaveTeamDialogOpen] = useState(false);
    const [teamLeaving, setTeamLeaving] = useState<Team | null>(null);

    const openLeaveTeamDialog = (team: Team) => {
        setTeamLeaving(team);
        setLeaveTeamDialogOpen(true);
    };

    return (
        <SettingsLayout
            lead="Your"
            accent="workspaces"
            description="Each workspace has its own channels, posts and people."
            actions={
                auth.canCreateWorkspaces || !currentTeam ? (
                    <CreateTeamModal>
                        <Button size="lg" data-test="teams-new-team-button">
                            <Plus /> New workspace
                        </Button>
                    </CreateTeamModal>
                ) : (
                    // More workspaces come with a paid plan.
                    <Button asChild size="lg" variant="secondary">
                        <Link
                            href={billing(currentTeam.slug).url}
                            data-test="teams-upgrade"
                        >
                            Upgrade to add workspaces
                        </Link>
                    </Button>
                )
            }
        >
            <Head title="Workspaces" />

            <motion.div variants={stagger} className="grid gap-3">
                {teams.map((team) => {
                    const canLeave = !team.isPersonal && team.role !== 'owner';
                    const canManage =
                        team.role === 'owner' || team.role === 'admin';

                    return (
                        <Panel
                            key={team.id}
                            data-test="team-row"
                            className="flex flex-col gap-4 rounded-[22px] p-4 sm:flex-row sm:items-center sm:p-5"
                        >
                            <div className="flex min-w-0 flex-1 items-center gap-4">
                                <WorkspaceTile
                                    name={team.name}
                                    className="size-12 text-base"
                                />
                                <div className="min-w-0">
                                    <p className="truncate font-display text-xl leading-tight font-extrabold tracking-[-0.02em]">
                                        {team.name}
                                    </p>
                                    <div className="mt-1.5 flex flex-wrap items-center gap-2">
                                        {team.role && team.roleLabel && (
                                            <RoleBadge
                                                role={team.role}
                                                label={team.roleLabel}
                                            />
                                        )}
                                        {team.isCurrent && (
                                            <span className="inline-flex h-8 items-center rounded-full bg-ok/10 px-3 text-sm font-medium text-ok">
                                                Current
                                            </span>
                                        )}
                                        {team.isPersonal && (
                                            <span className="text-sm text-muted-foreground">
                                                Personal
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                {canLeave && (
                                    <Button
                                        variant="ghost"
                                        data-test="team-leave-button"
                                        onClick={() =>
                                            openLeaveTeamDialog(team)
                                        }
                                    >
                                        <LogOut />
                                        Leave
                                    </Button>
                                )}
                                <Button variant="secondary" asChild>
                                    <Link
                                        href={edit(team.slug)}
                                        data-test={
                                            canManage
                                                ? 'team-edit-button'
                                                : 'team-view-button'
                                        }
                                    >
                                        {canManage ? 'Manage' : 'View members'}
                                        <ArrowRight />
                                    </Link>
                                </Button>
                            </div>
                        </Panel>
                    );
                })}
            </motion.div>

            {teams.length === 0 && (
                <motion.p
                    variants={fadeUp}
                    className="text-[15px] text-muted-foreground"
                >
                    You are not in any workspace yet. Create one to get started.
                </motion.p>
            )}

            <LeaveTeamModal
                team={teamLeaving}
                open={leaveTeamDialogOpen}
                onOpenChange={setLeaveTeamDialogOpen}
            />
        </SettingsLayout>
    );
}
