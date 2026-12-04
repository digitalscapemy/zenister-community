import { Link, router, usePage } from '@inertiajs/react';
import { Check, LogOut, Plus, Settings, UserRound } from 'lucide-react';
import { useState } from 'react';
import CreateTeamModal from '@/components/create-team-modal';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useInitials } from '@/hooks/use-initials';
import { useIsMobile } from '@/hooks/use-mobile';
import { logout } from '@/routes';
import { edit as editProfile } from '@/routes/profile';
import { edit as editWorkspace, switchMethod } from '@/routes/teams';
import type { Team } from '@/types';

const itemClass =
    'cursor-pointer gap-3 rounded-xl px-3 py-2.5 text-[15px] [&_svg]:size-[18px]';

/** Square tile with a workspace's initials. */
export function WorkspaceTile({
    name,
    className = 'size-10 text-sm',
}: {
    name: string;
    className?: string;
}) {
    const getInitials = useInitials();

    return (
        <span
            aria-hidden
            className={`grid shrink-0 place-items-center rounded-xl font-semibold text-[#111] ${className}`}
            style={{ background: 'linear-gradient(140deg, #ffb347, #ff4d9d)' }}
        >
            {getInitials(name)}
        </span>
    );
}

/**
 * The avatar at the end of the rail. Opens one menu for everything about
 * "where am I and who am I": current workspace, switching, creating a
 * workspace, workspace settings, account settings and log out.
 */
export function AccountMenu() {
    const { auth, currentTeam, teams } = usePage().props;
    const getInitials = useInitials();
    const isMobile = useIsMobile();
    const [createOpen, setCreateOpen] = useState(false);

    const switchTo = (team: Team) => {
        if (team.id === currentTeam?.id) {
            return;
        }

        router.visit(switchMethod(team.slug), {
            onFinish: () => {
                // The app's pages (/app/...) follow the current workspace. Stay
                // on the same screen, but at its start: a post or a batch
                // open now belongs to the other workspace.
                const section = window.location.pathname.match(/^\/app\/[^/]+/);

                if (section) {
                    router.visit(section[0], { replace: true });

                    return;
                }

                router.reload();
            },
        });
    };

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger
                    aria-label="Workspace and account menu"
                    data-test="account-menu-trigger"
                    className="grid size-10 shrink-0 place-items-center rounded-full text-xs font-semibold text-[#111] transition-transform outline-none hover:scale-105 focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 focus-visible:ring-offset-background data-[state=open]:ring-2 data-[state=open]:ring-foreground"
                    style={{
                        background: 'linear-gradient(140deg, #4cc9f0, #a07dff)',
                    }}
                >
                    {getInitials(auth.user.name)}
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    data-test="account-menu"
                    className="max-h-[min(34rem,calc(100dvh-5rem))] w-[19rem] max-w-[calc(100vw-1.5rem)] overflow-y-auto rounded-[20px] border-white/10 bg-popover p-2 shadow-2xl"
                    side={isMobile ? 'top' : 'right'}
                    align="end"
                    sideOffset={10}
                >
                    {currentTeam && (
                        <div className="flex items-center gap-3 rounded-2xl bg-panel-2 p-3">
                            <WorkspaceTile name={currentTeam.name} />
                            <div className="min-w-0">
                                <p className="text-[11px] font-semibold tracking-[0.08em] text-muted-foreground uppercase">
                                    Current workspace
                                </p>
                                <p
                                    data-test="account-menu-current-workspace"
                                    className="truncate font-display text-lg leading-tight font-extrabold tracking-[-0.02em]"
                                >
                                    {currentTeam.name}
                                </p>
                                {currentTeam.roleLabel && (
                                    <p className="text-sm text-muted-foreground">
                                        You are {currentTeam.roleLabel}
                                    </p>
                                )}
                            </div>
                        </div>
                    )}

                    {teams.length > 1 && (
                        <DropdownMenuGroup className="mt-1">
                            <DropdownMenuLabel className="px-3 pt-2.5 pb-1 text-xs font-medium text-muted-foreground">
                                Switch workspace
                            </DropdownMenuLabel>
                            {teams.map((team) => {
                                const current = team.id === currentTeam?.id;

                                return (
                                    <DropdownMenuItem
                                        key={team.id}
                                        data-test="workspace-switcher-item"
                                        aria-current={current || undefined}
                                        className={itemClass}
                                        onSelect={() => switchTo(team)}
                                    >
                                        <WorkspaceTile
                                            name={team.name}
                                            className="size-7 rounded-lg text-[11px]"
                                        />
                                        <span className="min-w-0 flex-1 truncate">
                                            {team.name}
                                        </span>
                                        {current && (
                                            <Check className="text-foreground!" />
                                        )}
                                    </DropdownMenuItem>
                                );
                            })}
                        </DropdownMenuGroup>
                    )}

                    <DropdownMenuGroup className="mt-1">
                        {auth.canCreateWorkspaces && (
                            <DropdownMenuItem
                                data-test="workspace-create"
                                className={itemClass}
                                onSelect={() => setCreateOpen(true)}
                            >
                                <Plus />
                                Create workspace
                            </DropdownMenuItem>
                        )}
                        {currentTeam && (
                            <DropdownMenuItem asChild className={itemClass}>
                                <Link
                                    href={editWorkspace(currentTeam.slug)}
                                    data-test="workspace-settings"
                                    prefetch
                                >
                                    <Settings />
                                    Workspace settings
                                </Link>
                            </DropdownMenuItem>
                        )}
                    </DropdownMenuGroup>

                    <DropdownMenuSeparator className="mx-1 my-2 bg-white/10" />

                    <DropdownMenuLabel className="px-3 py-1 font-normal">
                        <span className="block truncate text-[15px] font-semibold">
                            {auth.user.name}
                        </span>
                        <span className="block truncate text-sm text-muted-foreground">
                            {auth.user.email}
                        </span>
                    </DropdownMenuLabel>
                    <DropdownMenuGroup>
                        <DropdownMenuItem asChild className={itemClass}>
                            <Link
                                href={editProfile()}
                                data-test="account-settings"
                                prefetch
                            >
                                <UserRound />
                                Account settings
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild className={itemClass}>
                            <Link
                                className="w-full"
                                href={logout()}
                                as="button"
                                onClick={() => router.flushAll()}
                                data-test="logout-button"
                            >
                                <LogOut />
                                Log out
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuGroup>
                </DropdownMenuContent>
            </DropdownMenu>

            {auth.canCreateWorkspaces && (
                <CreateTeamModal
                    open={createOpen}
                    onOpenChange={setCreateOpen}
                />
            )}
        </>
    );
}
