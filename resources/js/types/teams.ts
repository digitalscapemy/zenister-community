/**
 * Workspaces are called "teams" in the code (models, tables, routes)
 * and "workspaces" everywhere the user can see.
 */
export type TeamRole = 'owner' | 'admin' | 'editor' | 'contributor' | 'viewer';

/** Mirrors `App\Enums\TeamPermission`. Check one with `useCan()`. */
export type TeamPermission =
    | 'team:update'
    | 'team:delete'
    | 'audit-log:view'
    | 'member:view'
    | 'member:add'
    | 'member:update'
    | 'member:remove'
    | 'member:limit-access'
    | 'ownership:transfer'
    | 'invitation:create'
    | 'invitation:cancel'
    | 'post:view'
    | 'post:draft'
    | 'post:manage-any-draft'
    | 'post:publish'
    | 'media:upload'
    | 'inbox:view'
    | 'inbox:reply'
    | 'inbox:note'
    | 'inbox:assign-self'
    | 'inbox:assign'
    | 'saved-reply:manage'
    | 'insights:view'
    | 'insights:export'
    | 'flow:view'
    | 'flow:manage'
    | 'channel:view'
    | 'channel:connect'
    | 'channel:configure'
    | 'set:manage'
    | 'connect-link:manage'
    | 'developer:view'
    | 'api-key:manage'
    | 'webhook:manage'
    | 'developer-log:view'
    | 'mcp:connect'
    | 'billing:view'
    | 'billing:manage';

export type Team = {
    id: number;
    name: string;
    slug: string;
    isPersonal: boolean;
    role?: TeamRole;
    roleLabel?: string;
    isCurrent?: boolean;
};

export type TeamMember = {
    id: number;
    name: string;
    email: string;
    avatar?: string | null;
    role: TeamRole;
    role_label: string;
};

/** `id` addresses the invitation inside the app; the emailed token is never sent to the browser. */
export type TeamInvitation = {
    id: number;
    email: string;
    role: TeamRole;
    role_label: string;
    created_at: string;
};

/** On the login and register pages: `code` is the token from the emailed link the visitor arrived with. */
export type TeamInvitationContext = {
    code: string;
    teamName: string;
};

/** An invitation waiting for the signed-in user, shown on Plan. */
export type PendingInvitation = {
    id: number;
    inviterName: string;
    team: {
        name: string;
        slug: string;
    };
};

/** What the signed-in user may do on the workspace settings page. */
export type TeamPermissions = {
    canUpdateTeam: boolean;
    canDeleteTeam: boolean;
    canAddMember: boolean;
    canUpdateMember: boolean;
    canRemoveMember: boolean;
    canCreateInvitation: boolean;
    canCancelInvitation: boolean;
};

export type RoleOption = {
    value: TeamRole;
    label: string;
    description: string;
};
