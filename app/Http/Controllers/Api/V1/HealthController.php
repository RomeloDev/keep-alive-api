<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HealthController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'service' => config('app.name'),
            'status' => 'Healthy',
            'timestamp' => now()->toIso8601String(),
        ], 200);
    }
}
