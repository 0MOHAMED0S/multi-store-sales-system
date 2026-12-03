<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSaleRequest;
use App\Http\Resources\InvoiceResource;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;

class SaleController extends Controller
{
    public function store(StoreSaleRequest $request, SaleService $saleService): JsonResponse
    {
        $idempotencyKey = (string) $request->attributes->get('idempotency_key');

        $result = $saleService->execute(
            employee: $request->user(),
            pieceCodes: $request->validated('items'),
            idempotencyKey: $idempotencyKey,
        );

        $status = $result->replayed ? 200 : 201;

        return response()
            ->json([
                'data' => new InvoiceResource($result->invoice),
                'meta' => [
                    'idempotent_replay' => $result->replayed,
                    'idempotency_key' => $idempotencyKey,
                ],
            ], $status)
            ->header('Idempotency-Replayed', $result->replayed ? 'true' : 'false');
    }
}
