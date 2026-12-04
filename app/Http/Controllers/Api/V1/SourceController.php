<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Flows\CreateSource;
use App\Actions\Flows\DeleteSource;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\FlowResource;
use App\Models\Flow;
use App\Models\Source;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Feeds (docs/API.md section 4.13): the RSS and Atom addresses a flow can
 * listen to. A flow names one in `trigger.config.source_id`.
 */
class SourceController extends ApiController
{
    /**
     * E58 · `GET /sources`. Sort: `-created_at` (fixed).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $statuses = Input::oneOf('status', $query['status'] ?? null, [Source::ACTIVE, Source::FAILING]);

        $sources = Source::query()
            ->where('team_id', $context->team->id)
            ->when($statuses !== [], fn ($sources) => $sources->whereIn('status', $statuses));

        [$rows, $next] = CursorPaginator::paginate(
            $sources,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "sources|{$context->team->id}|".implode(',', $statuses),
            fn (Source $source) => $source->getRawOriginal('created_at'),
            fn (Source $source) => $source->id,
        );

        return $this->page(array_values($rows->map(fn (Source $source) => FlowResource::source($source, DeleteSource::usedBy($source)))->all()), $next);
    }

    /**
     * E59 · `POST /sources`. The feed is read once to check it; the items
     * it already has do not set off a flow.
     */
    public function store(Request $request, CreateSource $action): JsonResponse
    {
        $body = Input::body($request, ['url' => true, 'title' => true, 'check_interval_minutes' => true]);

        $input = Validator::make($body, [
            'url' => ['required', 'string', 'max:2000'],
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'check_interval_minutes' => ['sometimes', 'integer', 'min:1'],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('add a feed: feeds set off real flows');

        $source = $action->handle($context->actor, $context->team, array_filter([
            'url' => $input['url'],
            'title' => $input['title'] ?? null,
            'interval_minutes' => $input['check_interval_minutes'] ?? null,
        ], fn ($value) => $value !== null));

        return response()->json(FlowResource::source($source->refresh()), Response::HTTP_CREATED);
    }

    /**
     * E60 · `DELETE /sources/{source_id}`. Refused while a flow listens to it.
     */
    public function destroy(Request $request, DeleteSource $action): Response
    {
        $context = $this->context($request);
        $context->requireLive('remove a feed');

        $id = $this->id($request, 'source', PublicId::SOURCE, 'source');

        $source = Source::query()->where('team_id', $context->team->id)->find($id)
            ?? throw Problem::notFound('source', $request->route('source'));

        $source->setRelation('team', $context->team);

        $usedBy = DeleteSource::usedBy($source);

        if ($usedBy !== []) {
            throw new Problem('resource_in_use', Response::HTTP_CONFLICT, 'A flow still listens to this feed. Change or delete the flow first.', [
                'used_by' => array_map(fn (Flow $flow) => PublicId::encode(PublicId::FLOW, $flow->id), $usedBy),
            ]);
        }

        $action->handle($context->actor, $source);

        return response()->noContent();
    }
}
