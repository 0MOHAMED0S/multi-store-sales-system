<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $invoices = Invoice::query()
            ->forStore($request->user()->store_id)
            ->with(['store', 'employee', 'items', 'treasuryMovement'])
            ->orderByDesc('id')
            ->paginate($perPage);

        return InvoiceResource::collection($invoices)->response();
    }

    public function show(Request $request, string $invoice): JsonResponse
    {
        $query = Invoice::query()
            ->forStore($request->user()->store_id)
            ->with(['store', 'employee', 'items', 'treasuryMovement']);

        $record = ctype_digit($invoice)
            ? $query->whereKey((int) $invoice)->first()
            : $query->where('invoice_number', $invoice)->first();

        if ($record === null) {
            return response()->json([
                'message' => 'Invoice not found.',
                'error_code' => 'INVOICE_NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => new InvoiceResource($record),
        ]);
    }
}
