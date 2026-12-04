<?php

namespace App\Posts;

use App\Models\Team;

/**
 * The posts module's view of the media library: look files up by ID, always
 * inside one workspace. Keeps posts independent of how media is stored, and
 * lets tests supply their own files.
 */
interface MediaLibrary
{
    /**
     * The files with these IDs that belong to the workspace and are not
     * deleted, keyed by ID. IDs that match nothing are simply missing.
     *
     * @param  list<string>  $ids
     * @return array<string, MediaItem>
     */
    public function find(Team|int $team, array $ids): array;
}
