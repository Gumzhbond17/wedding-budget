<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payers\DeletePayer;
use App\Actions\Payers\ListPayers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payers\PayerRequest;
use App\Http\Resources\PayerResource;
use App\Models\Payer;
use App\Models\Wedding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The wedding's payer list (Settings): who pays expenses, referenced by payments by id.
 */
class PayerController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:viewAny,App\Models\Payer,wedding', only: ['index']),
            new Middleware('can:create,App\Models\Payer,wedding', only: ['store']),
            new Middleware('can:update,payer', only: ['update']),
            new Middleware('can:delete,payer', only: ['destroy']),
        ];
    }

    public function index(Wedding $wedding, ListPayers $payers): AnonymousResourceCollection
    {
        return PayerResource::collection($payers->handle($wedding));
    }

    public function store(PayerRequest $request, Wedding $wedding): JsonResponse
    {
        return PayerResource::make($wedding->payers()->create($request->validated()))->response()->setStatusCode(201);
    }

    /**
     * Renaming keeps every payment and report line: they reference the payer by id.
     */
    public function update(PayerRequest $request, Wedding $wedding, Payer $payer): PayerResource
    {
        $payer->update($request->validated());

        return PayerResource::make($payer);
    }

    /**
     * 409 payer_in_use when payments still reference it (PayerInUseException).
     */
    public function destroy(Wedding $wedding, Payer $payer, DeletePayer $deletePayer): Response
    {
        $deletePayer->handle($payer);

        return response()->noContent();
    }
}
