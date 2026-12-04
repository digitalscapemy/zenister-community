<?php

namespace App\Enums;

/**
 * Everything a workspace member can be allowed to do.
 *
 * Which role gets which permission is decided in TeamRole::permissions(),
 * following the matrix in the product spec section 6.
 */
enum TeamPermission: string
{
    // Workspace settings
    case UpdateTeam = 'team:update';
    case DeleteTeam = 'team:delete';
    case ViewAuditLog = 'audit-log:view';

    // Members and invitations
    case ViewMembers = 'member:view';
    case AddMember = 'member:add';
    case UpdateMember = 'member:update';
    case RemoveMember = 'member:remove';
    case LimitMemberAccess = 'member:limit-access';
    case TransferOwnership = 'ownership:transfer';
    case CreateInvitation = 'invitation:create';
    case CancelInvitation = 'invitation:cancel';

    // Plan and composer
    case ViewPosts = 'post:view';
    /** Create, edit, duplicate and delete your own drafts; save batch rows as drafts. */
    case DraftPosts = 'post:draft';
    /** Edit and delete drafts made by other members. */
    case ManageAnyDraft = 'post:manage-any-draft';
    /** Schedule, queue, publish now, move, retry, delete scheduled or published posts, add after-publish actions. */
    case PublishPosts = 'post:publish';
    case UploadMedia = 'media:upload';

    // Inbox
    case ViewInbox = 'inbox:view';
    /** Reply, like, hide, and delete comments on the platform. */
    case ReplyInbox = 'inbox:reply';
    case WriteInboxNotes = 'inbox:note';
    /** Assign a thread to yourself and change the status of your own threads. */
    case AssignInboxToSelf = 'inbox:assign-self';
    /** Assign any thread to anyone and change any thread's status. */
    case AssignInbox = 'inbox:assign';
    case ManageSavedReplies = 'saved-reply:manage';

    // Insights
    case ViewInsights = 'insights:view';
    /** Export CSV and trigger "Sync now". */
    case ExportInsights = 'insights:export';

    // Flows
    case ViewFlows = 'flow:view';
    case ManageFlows = 'flow:manage';

    // Channels
    case ViewChannels = 'channel:view';
    /** Connect, reconnect, disconnect and pause channels. */
    case ConnectChannels = 'channel:connect';
    /** Edit queue slots and channel defaults. */
    case ConfigureChannels = 'channel:configure';
    case ManageSets = 'set:manage';
    case ManageConnectLinks = 'connect-link:manage';

    // Developer
    case ViewDeveloper = 'developer:view';
    case ManageApiKeys = 'api-key:manage';
    case ManageWebhooks = 'webhook:manage';
    case ViewDeveloperLogs = 'developer-log:view';
    /** Connect an MCP client. The client acts with the member's own role. */
    case ConnectMcp = 'mcp:connect';

    // Billing
    case ViewBilling = 'billing:view';
    case ManageBilling = 'billing:manage';
}
