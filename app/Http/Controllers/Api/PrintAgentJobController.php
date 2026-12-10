<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PrintJob;
use App\Services\Printing\PrintJobConflictException;
use App\Services\Printing\RemotePrintQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Endpoints que consume el print-agent remoto. El contrato completo está
 * documentado en docs/print-agent-remote-jobs.md.
 */
class PrintAgentJobController extends Controller
{
    public function __construct(private readonly RemotePrintQueue $queue) {}

    /**
     * POST /api/print-agent/jobs/claim
     * 200 con el trabajo (ya en processing) o 204 si no hay pendientes.
     */
    public function claim(Request $request): JsonResponse|Response
    {
        $data = $request->validate([
            'destination' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'request_id' => ['required', 'uuid'],
        ]);

        try {
            $job = $this->queue->claimNext($data['destination'], strtolower($data['request_id']));
        } catch (PrintJobConflictException $exception) {
            return $this->conflict($exception);
        }

        if ($job === null) {
            return response()->noContent();
        }

        return response()->json(['data' => $job->toAgentArray()]);
    }

    /**
     * GET /api/print-agent/jobs/{id}
     * Para que el agente concilie su estado local después de un corte.
     */
    public function show(PrintJob $printJob): JsonResponse
    {
        return response()->json(['data' => $printJob->toAgentArray()]);
    }

    /**
     * POST /api/print-agent/jobs/{id}/complete
     */
    public function complete(PrintJob $printJob): JsonResponse
    {
        try {
            $job = $this->queue->complete($printJob);
        } catch (PrintJobConflictException $exception) {
            return $this->conflict($exception);
        }

        return response()->json(['data' => $job->toAgentArray(withContent: false)]);
    }

    /**
     * POST /api/print-agent/jobs/{id}/fail
     */
    public function fail(Request $request, PrintJob $printJob): JsonResponse
    {
        $data = $request->validate([
            'error' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $job = $this->queue->fail($printJob, $data['error']);
        } catch (PrintJobConflictException $exception) {
            return $this->conflict($exception);
        }

        return response()->json(['data' => $job->toAgentArray(withContent: false)]);
    }

    private function conflict(PrintJobConflictException $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'data' => $exception->job->toAgentArray(withContent: false),
        ], Response::HTTP_CONFLICT);
    }
}
