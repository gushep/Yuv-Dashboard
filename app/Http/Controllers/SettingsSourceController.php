<?php

namespace App\Http\Controllers;

use App\Models\MondayConnection;
use App\Services\MetricsPeopleSettings;
use Illuminate\Http\JsonResponse;

class SettingsSourceController extends Controller
{
    public function show(): JsonResponse
    {
        $connection = MondayConnection::current();
        $metrics = $connection->metricSettings();

        return response()->json([
            'source' => MetricsPeopleSettings::enabled() ? 'metrics' : 'monday',
            'showMondayIntegration' => ! MetricsPeopleSettings::enabled() || (bool) config('metrics.mirror_to_monday'),
            'mirrorEnabled' => (bool) config('metrics.mirror_to_monday'),
            'metrics' => $metrics, 'capacityOverrides' => (object) $connection->resolvedCapacityOverrides(),
            'unresolvedPeople' => array_values(array_filter($metrics['team'], fn (array $member): bool => str_starts_with((string) $member['id'], 'legacy-'))),
        ]);
    }
}
