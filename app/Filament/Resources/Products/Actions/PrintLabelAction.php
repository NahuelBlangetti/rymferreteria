<?php

namespace App\Filament\Resources\Products\Actions;

use App\Filament\Resources\PrintJobs\PrintJobResource;
use App\Models\Product;
use App\Models\User;
use App\Services\Labels\ProductLabelEscPosBuilder;
use App\Services\Printing\RemotePrintQueue;
use App\Support\ProductBarcode;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Dos caminos según PRINT_AGENT_REMOTE_ENABLED:
 *  - activado: se encola un trabajo ZPL para la etiquetadora de la PC
 *    remota (RemotePrintQueue) y el resultado llega como notificación.
 *  - desactivado: ESC/POS a la impresora de tickets de esta PC, vía el
 *    navegador (print-agent-listener.blade.php), como hasta ahora.
 */
class PrintLabelAction
{
    public static function make(): Action
    {
        return Action::make('printLabel')
            ->label('Imprimir etiqueta')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->modalHeading('Imprimir etiqueta de código de barras')
            ->modalDescription(fn (): string => self::targetDescription())
            ->modalSubmitActionLabel('Imprimir')
            ->modalWidth('sm')
            ->disabled(fn (Product $record): bool => blank($record->barcode))
            ->tooltip(fn (Product $record): ?string => blank($record->barcode)
                ? 'Asigná un código de barras antes de imprimir'
                : null)
            ->schema([
                self::copiesInput('Cantidad de etiquetas'),
            ])
            ->action(function (Product $record, array $data, HasTable $livewire): void {
                if ($error = ProductBarcode::errorMessage($record->barcode, $record->id)) {
                    Notification::make()
                        ->title('No se puede imprimir: código inválido')
                        ->body($error . ' Corregilo con “Asignar código” antes de imprimir.')
                        ->danger()
                        ->send();

                    return;
                }

                $copies = (int) $data['copies'];

                if (RemotePrintQueue::enabled()) {
                    self::queueRemote([$record], $copies, 'Etiqueta enviada a la etiquetadora');

                    return;
                }

                try {
                    $ticket = app(ProductLabelEscPosBuilder::class)->build($record, $copies);
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->title('No se pudo generar la etiqueta')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                $livewire->dispatch('print-escpos-ticket', content: $ticket);
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('printLabels')
            ->label('Imprimir etiquetas')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->modalHeading('Imprimir etiquetas de código de barras')
            ->modalDescription(fn (Collection $records): string => self::scopeDescription($records->count()) . ' ' . self::targetDescription())
            ->modalSubmitActionLabel('Imprimir')
            ->modalWidth('sm')
            ->schema([
                self::copiesInput('Copias por producto'),
            ])
            ->action(function (Collection $records, array $data, HasTable $livewire): void {
                $withBarcode = $records->filter(fn (Product $product): bool => filled($product->barcode));
                $withoutBarcodeCount = $records->count() - $withBarcode->count();
                $invalid = $withBarcode->filter(
                    fn (Product $product): bool => ProductBarcode::errorMessage($product->barcode, $product->id) !== null
                );
                $printable = $withBarcode->reject(
                    fn (Product $product): bool => ProductBarcode::errorMessage($product->barcode, $product->id) !== null
                );

                if ($printable->isEmpty()) {
                    Notification::make()
                        ->title($invalid->isNotEmpty()
                            ? 'Ningún producto tiene un código de barras válido para imprimir'
                            : 'Ningún producto seleccionado tiene código de barras')
                        ->warning()
                        ->send();

                    return;
                }

                $copies = (int) $data['copies'];

                if (RemotePrintQueue::enabled()) {
                    if (! self::queueRemote($printable, $copies, 'Etiquetas enviadas a la etiquetadora')) {
                        return;
                    }
                } else {
                    $builder = app(ProductLabelEscPosBuilder::class);

                    try {
                        $ticket = $printable
                            ->map(fn (Product $product): string => $builder->build($product, $copies))
                            ->implode('');
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('No se pudo generar la etiqueta')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $livewire->dispatch('print-escpos-ticket', content: $ticket);
                }

                $warnings = [];
                if ($withoutBarcodeCount > 0) {
                    $warnings[] = "{$withoutBarcodeCount} sin código";
                }
                if ($invalid->isNotEmpty()) {
                    $warnings[] = "{$invalid->count()} con código inválido";
                }

                if ($warnings !== []) {
                    Notification::make()
                        ->title('Se omitieron productos: ' . implode(' · ', $warnings))
                        ->warning()
                        ->send();
                }
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function copiesInput(string $label): TextInput
    {
        return TextInput::make('copies')
            ->label($label)
            ->integer()
            ->default(RemotePrintQueue::defaultCopies())
            ->minValue(1)
            ->maxValue(RemotePrintQueue::maxCopies())
            ->required();
    }

    /**
     * Encola el trabajo y responde enseguida: la venta o la carga de
     * productos siguen mientras el agente imprime. El resultado llega
     * después como notificación (RemotePrintQueue::notifyRequester).
     *
     * @param  iterable<Product>  $products
     */
    private static function queueRemote(iterable $products, int $copies, string $title): bool
    {
        $user = auth()->user();

        try {
            app(RemotePrintQueue::class)->queueProductLabels(
                $products,
                $copies,
                $user instanceof User ? $user : null,
            );
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->title('No se pudo generar la etiqueta')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title($title)
            ->body('Quedó en la cola de impresión. Te avisamos cuando se imprima.')
            ->success()
            ->actions([
                Action::make('viewPrintJobs')
                    ->label('Ver cola')
                    ->url(PrintJobResource::getUrl()),
            ])
            ->send();

        return true;
    }

    private static function targetDescription(): string
    {
        if (! RemotePrintQueue::enabled()) {
            return 'Se envía a la impresora de tickets configurada en este navegador.';
        }

        $width = (string) (float) config('services.print_agent.labels.width_mm');
        $height = (string) (float) config('services.print_agent.labels.height_mm');

        return "Se envía a la etiquetadora ({$width} × {$height} mm) a través del agente de impresión.";
    }

    private static function scopeDescription(int $count): string
    {
        return $count === 1
            ? 'Se imprimirá la etiqueta de 1 producto.'
            : "Se imprimirán las etiquetas de {$count} productos.";
    }
}
