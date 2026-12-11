<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\GiftEnvelopes\ListGiftEnvelopes;
use App\Actions\GiftEnvelopes\ManageGiftEnvelope;
use App\Actions\GiftEnvelopes\SummarizeGiftEnvelopes;
use App\Http\Controllers\Controller;
use App\Http\Requests\GiftEnvelopes\ListGiftEnvelopesRequest;
use App\Http\Requests\GiftEnvelopes\StoreGiftEnvelopeRequest;
use App\Http\Requests\GiftEnvelopes\UpdateGiftEnvelopeRequest;
use App\Http\Resources\GiftEnvelopeResource;
use App\Models\GiftEnvelope;
use App\Models\Wedding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class GiftEnvelopeController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:viewAny,App\Models\GiftEnvelope,wedding', only: ['index']),
            new Middleware('can:create,App\Models\GiftEnvelope,wedding', only: ['store']),
            new Middleware('can:view,giftEnvelope', only: ['show']),
            new Middleware('can:update,giftEnvelope', only: ['update']),
            new Middleware('can:delete,giftEnvelope', only: ['destroy']),
        ];
    }

    /**
     * The page plus meta.summary: count and total for the whole wedding and for the filtered
     * list, then per guest group, per side and for drafts, each following the other filters.
     */
    public function index(ListGiftEnvelopesRequest $request, Wedding $wedding, ListGiftEnvelopes $envelopes, SummarizeGiftEnvelopes $summary): AnonymousResourceCollection
    {
        $criteria = $request->criteria(ListGiftEnvelopesRequest::DEFAULT_SORT);
        $totals = $summary->handle($wedding, $criteria);
        $money = fn (string $amount): array => ['amount' => $amount, 'currency' => $wedding->base_currency->value];

        return GiftEnvelopeResource::collection($envelopes->handle($wedding, $criteria))
            ->additional(['meta' => ['summary' => [
                'count' => $totals['count'],
                'drafts' => $totals['drafts'],
                'total' => $money($totals['total']),
                'filtered' => ['count' => $totals['filtered']['count'], 'total' => $money($totals['filtered']['total'])],
                'ungrouped' => ['count' => $totals['ungrouped']['count'], 'total' => $money($totals['ungrouped']['total'])],
                'groups' => array_map(fn (array $group): array => [
                    'id' => $group['id'],
                    'name' => $group['name'],
                    'count' => $group['count'],
                    'total' => $money($group['total']),
                ], $totals['groups']),
                // groom, bride, and none (side not specified), always all three.
                'sides' => array_map(fn (array $side): array => [
                    'count' => $side['count'],
                    'total' => $money($side['total']),
                ], $totals['sides']),
            ]]]);
    }

    public function store(StoreGiftEnvelopeRequest $request, Wedding $wedding, ManageGiftEnvelope $envelopes): JsonResponse
    {
        $envelope = $envelopes->create($wedding, $request->validated());

        return GiftEnvelopeResource::make($envelope->load('guestGroup'))->response()->setStatusCode(201);
    }

    public function show(Wedding $wedding, GiftEnvelope $giftEnvelope): GiftEnvelopeResource
    {
        return GiftEnvelopeResource::make($giftEnvelope->load('guestGroup'));
    }

    public function update(UpdateGiftEnvelopeRequest $request, Wedding $wedding, GiftEnvelope $giftEnvelope, ManageGiftEnvelope $envelopes): GiftEnvelopeResource
    {
        return GiftEnvelopeResource::make($envelopes->update($giftEnvelope, $request->validated())->load('guestGroup'));
    }

    /**
     * Soft delete: excluded from totals, kept for history.
     */
    public function destroy(Wedding $wedding, GiftEnvelope $giftEnvelope, ManageGiftEnvelope $envelopes): Response
    {
        $envelopes->delete($giftEnvelope);

        return response()->noContent();
    }
}
