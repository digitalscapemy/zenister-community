import { usePage } from '@inertiajs/react';
import type { TeamPermission } from '@/types';

/**
 * Ask whether the signed-in user may do something in the current workspace.
 *
 *     const can = useCan();
 *     can('post:publish') && <ScheduleButton />
 *
 * The server decides (TeamRole::permissions()); this only hides what would be refused anyway.
 */
export function useCan(): (permission: TeamPermission) => boolean {
    const { permissions } = usePage().props;

    return (permission) => permissions.includes(permission);
}
