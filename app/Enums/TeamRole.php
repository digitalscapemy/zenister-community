<?php

namespace App\Enums;

use App\Support\Cloud;

/**
 * The five workspace roles. See the product spec section 6 for the permission matrix.
 */
enum TeamRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Editor = 'editor';
    case Contributor = 'contributor';
    case Viewer = 'viewer';

    /**
     * Get the display label for the role.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * Get a one-sentence description of what the role can do.
     */
    public function description(): string
    {
        return match ($this) {
            self::Owner => __('Full control, including billing and deleting the workspace.'),
            self::Admin => __('Manages members, channels and workspace settings.'),
            self::Editor => __('Writes, schedules and publishes posts, and replies in the inbox.'),
            self::Contributor => __('Writes drafts. An editor or admin schedules them.'),
            self::Viewer => __('Can look at everything, but cannot change anything.'),
        };
    }

    /**
     * Get all the permissions for this role.
     *
     * @return array<TeamPermission>
     */
    public function permissions(): array
    {
        $permissions = $this->rolePermissions();

        // Self-hosted: no plans or invoices, so nobody sees billing.
        if (Cloud::selfHosted()) {
            $permissions = array_values(array_filter(
                $permissions,
                fn (TeamPermission $permission) => ! in_array($permission, [TeamPermission::ViewBilling, TeamPermission::ManageBilling], true),
            ));
        }

        return $permissions;
    }

    /**
     * @return array<TeamPermission>
     */
    private function rolePermissions(): array
    {
        return match ($this) {
            self::Owner => TeamPermission::cases(),
            self::Admin => [
                ...self::Editor->permissions(),
                TeamPermission::UpdateTeam,
                TeamPermission::ViewAuditLog,
                TeamPermission::AddMember,
                TeamPermission::UpdateMember,
                TeamPermission::RemoveMember,
                TeamPermission::LimitMemberAccess,
                TeamPermission::CreateInvitation,
                TeamPermission::CancelInvitation,
                TeamPermission::ConnectChannels,
                TeamPermission::ManageSets,
                TeamPermission::ManageConnectLinks,
                TeamPermission::ViewDeveloper,
                TeamPermission::ManageApiKeys,
                TeamPermission::ManageWebhooks,
                TeamPermission::ViewDeveloperLogs,
                TeamPermission::ViewBilling,
            ],
            self::Editor => [
                ...self::Contributor->permissions(),
                TeamPermission::ManageAnyDraft,
                TeamPermission::PublishPosts,
                TeamPermission::ReplyInbox,
                TeamPermission::AssignInbox,
                TeamPermission::ManageSavedReplies,
                TeamPermission::ExportInsights,
                TeamPermission::ManageFlows,
                TeamPermission::ConfigureChannels,
            ],
            self::Contributor => [
                ...self::Viewer->permissions(),
                TeamPermission::DraftPosts,
                TeamPermission::UploadMedia,
                TeamPermission::WriteInboxNotes,
                TeamPermission::AssignInboxToSelf,
            ],
            self::Viewer => [
                TeamPermission::ViewMembers,
                TeamPermission::ViewPosts,
                TeamPermission::ViewInbox,
                TeamPermission::ViewInsights,
                TeamPermission::ViewFlows,
                TeamPermission::ViewChannels,
                TeamPermission::ConnectMcp,
            ],
        };
    }

    /**
     * Determine if the role has the given permission.
     */
    public function hasPermission(TeamPermission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * Get the hierarchy level for this role.
     * Higher numbers indicate higher privileges.
     */
    public function level(): int
    {
        return match ($this) {
            self::Owner => 5,
            self::Admin => 4,
            self::Editor => 3,
            self::Contributor => 2,
            self::Viewer => 1,
        };
    }

    /**
     * Check if this role is at least as privileged as another role.
     */
    public function isAtLeast(TeamRole $role): bool
    {
        return $this->level() >= $role->level();
    }

    /**
     * Get the roles that can be assigned to workspace members (excludes Owner).
     *
     * @return array<array{value: string, label: string, description: string}>
     */
    public static function assignable(): array
    {
        return self::assignableBy(self::Owner);
    }

    /**
     * Get the roles the given role may hand out: never Owner, never above its own.
     *
     * @return array<array{value: string, label: string, description: string}>
     */
    public static function assignableBy(?TeamRole $actor): array
    {
        return collect(self::cases())
            ->filter(fn (self $role) => $role !== self::Owner && $actor !== null && $actor->isAtLeast($role))
            ->map(fn (self $role) => [
                'value' => $role->value,
                'label' => $role->label(),
                'description' => $role->description(),
            ])
            ->values()
            ->toArray();
    }
}
