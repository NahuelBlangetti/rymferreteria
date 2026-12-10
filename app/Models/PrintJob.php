<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trabajo de impresión que el print-agent remoto reclama por HTTP.
 * Ver App\Services\Printing\RemotePrintQueue para las transiciones.
 */
class PrintJob extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'En cola',
        self::STATUS_PROCESSING => 'Imprimiendo',
        self::STATUS_COMPLETED => 'Impreso',
        self::STATUS_FAILED => 'Falló',
    ];

    public const TYPE_PRODUCT_LABEL = 'product_label';

    public const FORMAT_ZPL = 'zpl';

    protected $fillable = [
        'user_id',
        'destination',
        'type',
        'format',
        'content',
        'copies',
        'description',
        'meta',
        'status',
        'claim_request_id',
        'error_message',
        'claimed_at',
        'completed_at',
        'failed_at',
    ];

    protected $casts = [
        'copies' => 'integer',
        'meta' => 'array',
        'claimed_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    /**
     * Solo "uuid" se autogenera: "id" sigue siendo autoincremental y define
     * el orden de la cola.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[$status] ?? (string) $status;
    }

    /**
     * Representación que recibe el print-agent. "content" se imprime tal
     * cual y una sola vez: las copias ya van dentro del ZPL (^PQ).
     *
     * @return array<string, mixed>
     */
    public function toAgentArray(bool $withContent = true): array
    {
        $data = [
            'id' => $this->uuid,
            'destination' => $this->destination,
            'type' => $this->type,
            'format' => $this->format,
            'copies' => $this->copies,
            'description' => $this->description,
            'media' => $this->meta['media'] ?? null,
            'status' => $this->status,
            'error_message' => $this->error_message,
            'created_at' => $this->created_at?->toIso8601String(),
            'claimed_at' => $this->claimed_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'failed_at' => $this->failed_at?->toIso8601String(),
        ];

        if ($withContent) {
            $data['content'] = $this->content;
        }

        return $data;
    }
}
