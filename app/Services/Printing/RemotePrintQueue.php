<?php

namespace App\Services\Printing;

use App\Models\PrintJob;
use App\Models\Product;
use App\Models\User;
use App\Services\Labels\ProductLabelZplBuilder;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cola de impresión para el print-agent remoto (modo pull).
 *
 * Garantía: un trabajo se entrega para imprimir como máximo una vez.
 *  - Reclamar pasa pending → processing en un UPDATE condicional, así que
 *    dos reclamos concurrentes nunca se llevan el mismo trabajo.
 *  - El agente manda un request_id por reclamo: si reintenta con el mismo
 *    (porque se perdió la respuesta), recibe el mismo trabajo y no otro.
 *  - Un trabajo en processing no vuelve solo a pending: si el agente se
 *    cae sin confirmar, queda así para que una persona decida reimprimir.
 *  - Confirmar completed/failed dos veces devuelve el estado actual sin
 *    volver a notificar.
 */
class RemotePrintQueue
{
    private const CLAIM_ATTEMPTS = 5;

    private const MAX_ERROR_LENGTH = 2000;

    public function __construct(private readonly ProductLabelZplBuilder $labels) {}

    public static function enabled(): bool
    {
        return (bool) config('services.print_agent.remote_enabled');
    }

    public static function labelDestination(): string
    {
        return (string) config('services.print_agent.labels.destination', 'product_labels');
    }

    public static function maxCopies(): int
    {
        return max(1, (int) config('services.print_agent.labels.max_copies', 100));
    }

    public static function defaultCopies(): int
    {
        return min(max(1, (int) config('services.print_agent.labels.default_copies', 1)), self::maxCopies());
    }

    /**
     * Encola un único trabajo con las etiquetas de todos los productos
     * (un bloque ^XA…^XZ por producto, cada uno con ^PQ = copias).
     *
     * @param  iterable<Product>  $products
     *
     * @throws InvalidArgumentException si las copias están fuera de rango o
     *                                  algún producto no tiene un código imprimible.
     */
    public function queueProductLabels(iterable $products, int $copies, ?User $user = null): PrintJob
    {
        $maxCopies = self::maxCopies();

        if ($copies < 1 || $copies > $maxCopies) {
            throw new InvalidArgumentException("La cantidad de copias debe estar entre 1 y {$maxCopies}.");
        }

        $products = collect($products)->values();

        if ($products->isEmpty()) {
            throw new InvalidArgumentException('No hay productos para imprimir.');
        }

        $content = $products
            ->map(fn (Product $product): string => $this->labels->build($product, $copies))
            ->implode('');

        $description = $products->count() === 1
            ? $products->first()->name
            : "Etiquetas de {$products->count()} productos";

        return PrintJob::create([
            'user_id' => $user?->getKey(),
            'destination' => self::labelDestination(),
            'type' => PrintJob::TYPE_PRODUCT_LABEL,
            'format' => PrintJob::FORMAT_ZPL,
            'content' => $content,
            'copies' => $copies,
            'description' => Str::limit($description, 250),
            'meta' => [
                'media' => $this->labels->media(),
                'product_ids' => $products->pluck('id')->all(),
            ],
            'status' => PrintJob::STATUS_PENDING,
        ]);
    }

    /**
     * Toma el trabajo pendiente más antiguo del destino y lo deja en
     * processing. Devuelve null si no hay nada para imprimir.
     *
     * @throws PrintJobConflictException si el request_id ya se usó para otro destino.
     */
    public function claimNext(string $destination, string $requestId): ?PrintJob
    {
        if ($replay = $this->claimedWith($requestId, $destination)) {
            return $replay;
        }

        for ($attempt = 0; $attempt < self::CLAIM_ATTEMPTS; $attempt++) {
            $candidateId = PrintJob::query()
                ->where('destination', $destination)
                ->where('status', PrintJob::STATUS_PENDING)
                ->orderBy('id')
                ->value('id');

            if ($candidateId === null) {
                return null;
            }

            try {
                $claimed = PrintJob::query()
                    ->whereKey($candidateId)
                    ->where('status', PrintJob::STATUS_PENDING)
                    ->update([
                        'status' => PrintJob::STATUS_PROCESSING,
                        'claim_request_id' => $requestId,
                        'claimed_at' => now(),
                    ]);
            } catch (UniqueConstraintViolationException) {
                // Un reintento concurrente con el mismo request_id ya reclamó.
                return $this->claimedWith($requestId, $destination);
            }

            if ($claimed === 1) {
                return PrintJob::query()->find($candidateId);
            }

            // Otro agente se lo llevó entre el SELECT y el UPDATE: probar el siguiente.
        }

        return null;
    }

    /**
     * @throws PrintJobConflictException
     */
    public function complete(PrintJob $job): PrintJob
    {
        return $this->finish($job, PrintJob::STATUS_COMPLETED, [
            'completed_at' => now(),
        ]);
    }

    /**
     * @throws PrintJobConflictException
     */
    public function fail(PrintJob $job, string $error): PrintJob
    {
        return $this->finish($job, PrintJob::STATUS_FAILED, [
            'failed_at' => now(),
            'error_message' => Str::limit(trim($error), self::MAX_ERROR_LENGTH),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function finish(PrintJob $job, string $status, array $attributes): PrintJob
    {
        $updated = PrintJob::query()
            ->whereKey($job->getKey())
            ->where('status', PrintJob::STATUS_PROCESSING)
            ->update(['status' => $status] + $attributes);

        $job->refresh();

        if ($updated === 1) {
            $this->notifyRequester($job);

            return $job;
        }

        if ($job->status === $status) {
            return $job; // Confirmación repetida: sin cambios ni avisos nuevos.
        }

        throw new PrintJobConflictException($job, match ($job->status) {
            PrintJob::STATUS_PENDING => 'El trabajo todavía no fue reclamado.',
            PrintJob::STATUS_COMPLETED => 'El trabajo ya fue confirmado como impreso.',
            PrintJob::STATUS_FAILED => 'El trabajo ya fue informado como fallido.',
            default => "El trabajo está en estado \"{$job->status}\".",
        });
    }

    private function claimedWith(string $requestId, string $destination): ?PrintJob
    {
        $job = PrintJob::query()->where('claim_request_id', $requestId)->first();

        if ($job !== null && $job->destination !== $destination) {
            throw new PrintJobConflictException($job, 'Ese request_id ya se usó para reclamar un trabajo de otro destino.');
        }

        return $job;
    }

    private function notifyRequester(PrintJob $job): void
    {
        $user = $job->user;

        if ($user === null) {
            return;
        }

        $notification = $job->status === PrintJob::STATUS_COMPLETED
            ? Notification::make()
                ->title('Etiqueta impresa')
                ->body($job->description)
                ->success()
            : Notification::make()
                ->title('No se pudo imprimir la etiqueta')
                ->body("{$job->description}: {$job->error_message}")
                ->danger();

        $notification->sendToDatabase($user);
    }
}
