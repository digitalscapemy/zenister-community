<?php

namespace Tests\Feature\Teams;

use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_there_are_exactly_five_roles_in_order_of_privilege(): void
    {
        $this->assertSame(
            ['owner', 'admin', 'editor', 'contributor', 'viewer'],
            array_column(TeamRole::cases(), 'value'),
        );

        $levels = array_map(fn (TeamRole $role) => $role->level(), TeamRole::cases());

        $this->assertSame([5, 4, 3, 2, 1], $levels);
    }

    public function test_the_owner_has_every_permission(): void
    {
        $this->assertSame(TeamPermission::cases(), TeamRole::Owner->permissions());
    }

    public function test_the_admin_has_everything_except_owner_only_actions(): void
    {
        $missing = array_values(array_filter(
            TeamPermission::cases(),
            fn (TeamPermission $permission) => ! TeamRole::Admin->hasPermission($permission),
        ));

        $this->assertEqualsCanonicalizing([
            TeamPermission::DeleteTeam,
            TeamPermission::TransferOwnership,
            TeamPermission::ManageBilling,
        ], $missing);
    }

    public function test_the_editor_publishes_but_does_not_manage_the_workspace(): void
    {
        $editor = TeamRole::Editor;

        foreach ([
            TeamPermission::DraftPosts,
            TeamPermission::ManageAnyDraft,
            TeamPermission::PublishPosts,
            TeamPermission::UploadMedia,
            TeamPermission::ReplyInbox,
            TeamPermission::AssignInbox,
            TeamPermission::ManageSavedReplies,
            TeamPermission::ExportInsights,
            TeamPermission::ManageFlows,
            TeamPermission::ConfigureChannels,
        ] as $allowed) {
            $this->assertTrue($editor->hasPermission($allowed), $allowed->value);
        }

        foreach ([
            TeamPermission::ConnectChannels,
            TeamPermission::ManageSets,
            TeamPermission::ManageConnectLinks,
            TeamPermission::ViewDeveloper,
            TeamPermission::ManageApiKeys,
            TeamPermission::ManageWebhooks,
            TeamPermission::ViewDeveloperLogs,
            TeamPermission::CreateInvitation,
            TeamPermission::UpdateMember,
            TeamPermission::RemoveMember,
            TeamPermission::ViewBilling,
            TeamPermission::UpdateTeam,
            TeamPermission::ViewAuditLog,
        ] as $denied) {
            $this->assertFalse($editor->hasPermission($denied), $denied->value);
        }
    }

    public function test_the_contributor_only_drafts(): void
    {
        $this->assertEqualsCanonicalizing([
            ...TeamRole::Viewer->permissions(),
            TeamPermission::DraftPosts,
            TeamPermission::UploadMedia,
            TeamPermission::WriteInboxNotes,
            TeamPermission::AssignInboxToSelf,
        ], TeamRole::Contributor->permissions());

        $this->assertFalse(TeamRole::Contributor->hasPermission(TeamPermission::PublishPosts));
    }

    public function test_the_viewer_is_read_only(): void
    {
        $this->assertEqualsCanonicalizing([
            TeamPermission::ViewMembers,
            TeamPermission::ViewPosts,
            TeamPermission::ViewInbox,
            TeamPermission::ViewInsights,
            TeamPermission::ViewFlows,
            TeamPermission::ViewChannels,
            TeamPermission::ConnectMcp,
        ], TeamRole::Viewer->permissions());
    }

    public function test_a_role_can_only_hand_out_roles_at_or_below_its_own_and_never_owner(): void
    {
        $this->assertSame(
            ['admin', 'editor', 'contributor', 'viewer'],
            array_column(TeamRole::assignableBy(TeamRole::Owner), 'value'),
        );
        $this->assertSame(
            ['admin', 'editor', 'contributor', 'viewer'],
            array_column(TeamRole::assignableBy(TeamRole::Admin), 'value'),
        );
        $this->assertSame(
            ['editor', 'contributor', 'viewer'],
            array_column(TeamRole::assignableBy(TeamRole::Editor), 'value'),
        );
        $this->assertSame([], TeamRole::assignableBy(null));
    }

    public function test_the_workspace_gate_checks_the_current_or_a_given_workspace(): void
    {
        $user = User::factory()->create();
        $other = Team::factory()->create();
        $other->members()->attach($user, ['role' => TeamRole::Viewer->value]);

        $this->actingAs($user);

        // Owner of the current (personal) workspace.
        $this->assertTrue(Gate::allows('workspace', TeamPermission::PublishPosts));
        $this->assertTrue($user->hasTeamPermission($user->currentTeam, TeamPermission::PublishPosts));

        // Viewer of the other one.
        $this->assertFalse(Gate::allows('workspace', [TeamPermission::PublishPosts, $other]));
        $this->assertTrue(Gate::allows('workspace', [TeamPermission::ViewPosts, $other]));

        // Not a member at all.
        $this->assertFalse(Gate::allows('workspace', [TeamPermission::ViewPosts, Team::factory()->create()]));
    }

    public function test_permissions_for_the_current_workspace_are_shared_with_the_frontend(): void
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Contributor->value]);
        $user->switchTeam($team);

        $this->actingAs($user)
            ->get(route('plan'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentTeam.role', 'contributor')
                ->where('permissions', array_map(
                    fn (TeamPermission $permission) => $permission->value,
                    TeamRole::Contributor->permissions(),
                )),
            );
    }

    public function test_old_member_rows_become_editors(): void
    {
        $user = User::factory()->create();
        $inviter = User::factory()->create();
        $team = Team::factory()->create();

        DB::table('team_members')->insert([
            'team_id' => $team->id, 'user_id' => $user->id, 'role' => 'member',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('team_invitations')->insert([
            'code' => str_repeat('a', 64), 'team_id' => $team->id, 'email' => 'old@example.com',
            'role' => 'member', 'invited_by' => $inviter->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_11_25_200000_convert_member_role_to_workspace_roles.php');
        $migration->up();

        $this->assertSame(TeamRole::Editor, $user->teamRole($team));
        $this->assertDatabaseHas('team_invitations', ['email' => 'old@example.com', 'role' => 'editor']);
        $this->assertDatabaseMissing('team_members', ['role' => 'member']);
    }

    public function test_the_bare_plan_path_redirects_to_the_current_workspace(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/plan')
            ->assertRedirect(route('plan'));

        auth()->logout();

        $this->get('/plan')->assertRedirect(route('login'));
    }
}
