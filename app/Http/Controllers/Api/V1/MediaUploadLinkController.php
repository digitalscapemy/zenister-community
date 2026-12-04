<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Input;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\UploadLinks\UploadLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Hosted media upload links (docs/API.md section 4.4, E15 and E16): make a
 * link to a small page where a person drops files into the workspace's
 * media library without signing in, then ask which files arrived.
 *
 * The files are uploaded as the member who created the key, through the
 * library's own upload flow; the link is limited by number of files, by
 * bytes and by the plan's storage (App\Api\UploadLinks\UploadLinks).
 * Media has a test copy, so a test key can make a link: its files are test
 * files.
 */
class MediaUploadLinkController extends ApiController
{
    /**
     * E15 · `POST /media/upload_links`. The answer is the only place the
     * link's address is given: the token in it is stored hashed.
     */
    public function store(Request $request, UploadLinks $links): JsonResponse
    {
        $body = Input::body($request, ['max_files' => true, 'max_total_bytes' => true, 'expires_in_minutes' => true]);

        $bounds = UploadLinks::bounds();

        $input = Validator::make($body, [
            'max_files' => ['sometimes', 'integer', 'min:1', "max:{$bounds['max_files']}"],
            'max_total_bytes' => ['sometimes', 'integer', 'min:1', "max:{$bounds['max_total_bytes']}"],
            'expires_in_minutes' => ['sometimes', 'integer', "min:{$bounds['min_minutes']}", "max:{$bounds['max_minutes']}"],
        ])->validate();

        $context = $this->context($request);

        [$link, $url] = $links->create(
            $context->team,
            $context->actor,
            $context->livemode(),
            $context->key,
            maxFiles: isset($input['max_files']) ? (int) $input['max_files'] : null,
            minutes: isset($input['expires_in_minutes']) ? (int) $input['expires_in_minutes'] : null,
            maxTotalBytes: isset($input['max_total_bytes']) ? (int) $input['max_total_bytes'] : null,
        );

        return response()->json($links->present($link, $url), 201);
    }

    /**
     * E16 · `GET /media/upload_links/{upload_link_id}`: where the link
     * stands, and the files that arrived through it (some may still be
     * `processing`).
     */
    public function show(Request $request, UploadLinks $links): JsonResponse
    {
        Input::query($request, []);

        $context = $this->context($request);
        $id = $request->route('upload_link');

        $link = $links->find($context->team, PublicId::uuid(PublicId::UPLOAD_LINK, $id), $context->livemode())
            ?? throw Problem::notFound('upload_link', $id);

        return response()->json($links->present($link));
    }
}
