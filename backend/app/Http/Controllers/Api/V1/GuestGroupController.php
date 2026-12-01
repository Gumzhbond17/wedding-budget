<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\GuestGroups\DeleteGuestGroup;
use App\Actions\GuestGroups\ListGuestGroups;
use App\Http\Controllers\Controller;
use App\Http\Requests\GuestGroups\GuestGroupRequest;
use App\Http\Resources\GuestGroupResource;
use App\Models\GuestGroup;
use App\Models\Wedding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The wedding's guest groups (Settings): who gave gift envelopes, referenced by envelopes by id.
 */
class GuestGroupController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:viewAny,App\Models\GuestGroup,wedding', only: ['index']),
            new Middleware('can:create,App\Models\GuestGroup,wedding', only: ['store']),
            new Middleware('can:update,guestGroup', only: ['update']),
            new Middleware('can:delete,guestGroup', only: ['destroy']),
        ];
    }

    public function index(Wedding $wedding, ListGuestGroups $groups): AnonymousResourceCollection
    {
        return GuestGroupResource::collection($groups->handle($wedding));
    }

    public function store(GuestGroupRequest $request, Wedding $wedding): JsonResponse
    {
        return GuestGroupResource::make($wedding->guestGroups()->create($request->validated()))->response()->setStatusCode(201);
    }

    /**
     * Renaming keeps every envelope and report line: they reference the group by id.
     */
    public function update(GuestGroupRequest $request, Wedding $wedding, GuestGroup $guestGroup): GuestGroupResource
    {
        $guestGroup->update($request->validated());

        return GuestGroupResource::make($guestGroup);
    }

    /**
     * 409 guest_group_in_use when envelopes still reference it (GuestGroupInUseException).
     */
    public function destroy(Wedding $wedding, GuestGroup $guestGroup, DeleteGuestGroup $deleteGroup): Response
    {
        $deleteGroup->handle($guestGroup);

        return response()->noContent();
    }
}
