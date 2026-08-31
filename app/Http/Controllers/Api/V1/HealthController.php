<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /**
     * Report that the API is up.
     *
     * A liveness check, not a readiness one: it answers "is this process
     * serving requests", and deliberately touches no database, cache or queue.
     * Monitoring that cannot separate "the API is down" from "a dependency it
     * needs is down" pages the wrong person.
     *
     * The payload is unwrapped rather than carrying the usual `data` envelope,
     * because the consumers are load balancers and uptime monitors matching a
     * fixed string, not the typed frontend client.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['status' => 'healthy']);
    }
}
