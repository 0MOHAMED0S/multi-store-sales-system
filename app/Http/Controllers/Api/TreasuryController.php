<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateTreasuryStatusRequest;
use App\Http\Resources\TreasuryMovementResource;
use App\Http\Resources\TreasuryResource;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TreasuryController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $treasury = Treasury::query()
            ->where('store_id', $request->user()->store_id)
            ->with([
                'store',
                'movements' => fn ($query) => $query->limit(20),
            ])
            ->firstOrFail();

        return response()->json([
            'data' => new TreasuryResource($treasury),
        ]);
    }

    public function movements(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $movements = TreasuryMovement::query()
            ->forStore($request->user()->store_id)
            ->orderByDesc('id')
            ->paginate($perPage);

        return TreasuryMovementResource::collection($movements)->response();
    }

    public function updateStatus(UpdateTreasuryStatusRequest $request): JsonResponse
    {
        $treasury = Treasury::query()
            ->where('store_id', $request->user()->store_id)
            ->firstOrFail();

        $treasury->update([
            'status' => $request->validated('status'),
        ]);

        return response()->json([
            'data' => new TreasuryResource($treasury->load('store')),
        ]);
    }
}
