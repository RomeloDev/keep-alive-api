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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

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
    public function update(
        UpdateMonitorRequest $request,
        Monitor $monitor
    ): MonitorResource {
        $validated = $request->validated();

        $updatedMonitor = DB::transaction(
            function () use ($monitor, $validated): Monitor {
                $lockedMonitor = Monitor::query()
                    ->lockForUpdate()
                    ->findOrFail($monitor->getKey());

                Gate::authorize('update', $lockedMonitor);

                $lockedMonitor->fill($validated);

                $intervalChanged = $lockedMonitor
                    ->isDirty('interval_minutes');

                $timeoutChanged = $lockedMonitor
                    ->isDirty('timeout_seconds');

                if ($intervalChanged) {
                    $lockedMonitor->next_check_at =
                        $lockedMonitor->is_active
                            ? now('UTC')->addMinutes(
                                $lockedMonitor->interval_minutes
                            )
                            : null;
                }

                if ($intervalChanged || $timeoutChanged) {
                    $lockedMonitor->schedule_version++;
                }

                if (! $lockedMonitor->save()) {
                    throw new RuntimeException(
                        'Failed to update monitor.'
                    );
                }

                return $lockedMonitor->refresh();
            }
        );

        return new MonitorResource($updatedMonitor);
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

        $updatedMonitor = DB::transaction(
            function () use ($monitor): Monitor {
                $lockedMonitor = Monitor::query()
                    ->lockForUpdate()
                    ->findOrFail($monitor->getKey());

                Gate::authorize('update', $lockedMonitor);

                if ($lockedMonitor->is_active || $lockedMonitor->next_check_at !== null) {
                    $lockedMonitor->schedule_version++;
                }

                $lockedMonitor->is_active = false;
                $lockedMonitor->next_check_at = null;

                if (! $lockedMonitor->save()) {
                    throw new RuntimeException(
                        'Failed to pause monitor.'
                    );
                }

                return $lockedMonitor->refresh();
            }
        );

        return new MonitorResource($updatedMonitor);
    }

    public function resume(Monitor $monitor): MonitorResource
    {
        Gate::authorize('update', $monitor);

        $updatedMonitor = DB::transaction(
            function () use ($monitor): Monitor {
                $lockedMonitor = Monitor::query()
                    ->lockForUpdate()
                    ->findOrFail($monitor->getKey());

                Gate::authorize('update', $lockedMonitor);

                if (! $lockedMonitor->is_active) {
                    $lockedMonitor->is_active = true;
                    $lockedMonitor->next_check_at = now('UTC');
                    $lockedMonitor->schedule_version++;

                    if (! $lockedMonitor->save()) {
                        throw new RuntimeException(
                            'Failed to resume monitor.'
                        );
                    }
                }

                return $lockedMonitor->refresh();
            }
        );

        return new MonitorResource($updatedMonitor);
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
