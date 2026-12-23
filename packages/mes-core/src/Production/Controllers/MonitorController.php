<?php

namespace MesCore\Production\Controllers;

use Illuminate\Http\JsonResponse;
use MesCore\Http\Controller;
use MesCore\Production\Services\MonitorData;

class MonitorController extends Controller
{
    public function show(MonitorData $monitor, string $screen): JsonResponse
    {
        return response()->json($monitor->read($screen))->header('Cache-Control', 'private, no-store');
    }
}
