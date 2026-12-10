<?php

use App\Http\Controllers\Api\PrintAgentJobController;
use App\Http\Middleware\AuthenticatePrintAgent;
use Illuminate\Support\Facades\Route;

/*
| Print-agent remoto (modo pull). El throttle va antes de la autenticación
| para frenar intentos de adivinar el token. Contrato:
| docs/print-agent-remote-jobs.md
*/
Route::prefix('print-agent')
    ->name('print-agent.')
    ->middleware(['throttle:120,1', AuthenticatePrintAgent::class])
    ->group(function (): void {
        Route::post('jobs/claim', [PrintAgentJobController::class, 'claim'])->name('jobs.claim');
        Route::get('jobs/{printJob:uuid}', [PrintAgentJobController::class, 'show'])->name('jobs.show');
        Route::post('jobs/{printJob:uuid}/complete', [PrintAgentJobController::class, 'complete'])->name('jobs.complete');
        Route::post('jobs/{printJob:uuid}/fail', [PrintAgentJobController::class, 'fail'])->name('jobs.fail');
    });
