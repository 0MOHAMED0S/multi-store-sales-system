<?php

namespace App\Http\Controllers\Api;

use App\Enums\PieceStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PieceResource;
use App\Models\Piece;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PieceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Piece::query()
            ->forStore($request->user()->store_id)
            ->orderBy('id');

        $status = $request->query('status');
        if (is_string($status) && PieceStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        return PieceResource::collection($query->get())->response();
    }

    public function show(Request $request, string $code): JsonResponse
    {
        $piece = Piece::query()
            ->forStore($request->user()->store_id)
            ->where('code', strtolower(trim($code)))
            ->first();

        if ($piece === null) {
            return response()->json([
                'message' => 'Piece not found in your store.',
                'error_code' => 'PIECE_NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'data' => new PieceResource($piece),
        ]);
    }
}
