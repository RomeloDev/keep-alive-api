<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Monitor\IndexMonitorRequest;
use App\Http\Requests\Monitor\StoreMonitorRequest;
use App\Http\Requests\Monitor\UpdateMonitorRequest;
use App\Http\Resources\MonitorResource;
use App\Models\Monitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class MonitorController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(IndexMonitorRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $query = $request->user()->monitors();

        if (isset($validated['search'])) {
            $search = $validated['search'];

            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('url', 'like', "%{$search}%");
            });
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['is_active'])) {
            $query->where(
                'is_active',
                $request->boolean('is_active')
            );
        }

        $sortBy = $validated['sort_by'] ?? 'id';
        $query->orderBy($sortBy, $validated['sort_direction'] ?? 'desc');

        if ($sortBy !== 'id') {
            $query->orderByDesc('id');
        }

        $monitors = $query
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        return MonitorResource::collection($monitors);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreMonitorRequest $request): JsonResponse
    {
        $monitor = $request->user()->monitors()->make($request->validated());

        $monitor->next_check_at = now();

        $monitor->save();

        return (new MonitorResource($monitor->refresh()))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified resource.
     */
    public function show(Monitor $monitor): MonitorResource
    {
        Gate::authorize('view', $monitor);

        return new MonitorResource($monitor);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateMonitorRequest $request, Monitor $monitor): MonitorResource
    {
        $monitor->fill($request->validated());

        if (
            $monitor->isDirty('interval_minutes')
            && $monitor->is_active
        ) {
            $monitor->next_check_at = now()->addMinutes(
                $monitor->interval_minutes
            );
        }

        $monitor->save();

        return new MonitorResource($monitor->refresh());
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Monitor $monitor): Response
    {
        Gate::authorize('delete', $monitor);

        $monitor->delete();

        return response()->noContent();
    }

    public function pause(Monitor $monitor): MonitorResource
    {
        Gate::authorize('update', $monitor);

        $monitor->is_active = false;
        $monitor->next_check_at = null;

        $monitor->save();

        return new MonitorResource($monitor->refresh());
    }

    public function resume(Monitor $monitor): MonitorResource
    {
        Gate::authorize('update', $monitor);

        if (! $monitor->is_active) {
            $monitor->is_active = true;
            $monitor->next_check_at = now();
            $monitor->save();
        }

        return new MonitorResource($monitor->refresh());
    }

    public function statistics(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Monitor::class);

        $user = $request->user();

        return response()->json([
            'total' => $user->monitors()->count(),
            'active' => $user->monitors()->where('is_active', true)->count(),
            'paused' => $user->monitors()->where('is_active', false)->count(),
            'up' => $user->monitors()->where('is_active', true)->where('status', 'up')->count(),
            'down' => $user->monitors()->where('is_active', true)->where('status', 'down')->count(),
            'pending' => $user->monitors()->where('is_active', true)->where('status', 'pending')->count(),
        ]);
    }
}
