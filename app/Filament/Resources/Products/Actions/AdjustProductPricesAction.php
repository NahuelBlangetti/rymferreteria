<?php

namespace App\Filament\Resources\Products\Actions;

use App\Models\Product;
use App\Models\Supplier;
use App\Services\ProductPriceBulkService;
use App\Support\PriceRounding;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;

class AdjustProductPricesAction
{
    /** Un precio que se mueve en cada opción: $1.694 → $1.690, $1.700 o $2.000. */
    private const EXAMPLE_PRICE = 1694.0;

    /** @var array<int, string> */
    private const ROUNDING_CHOICES = [
        0 => 'No redondear',
        10 => 'A la decena',
        100 => 'A la centena',
        1000 => 'A $1.000',
    ];

    public static function make(?int $fixedSupplierId = null): Action
    {
        return Action::make('adjustPrices')
            ->label($fixedSupplierId ? 'Ajustar precios' : 'Ajuste masivo de precios')
            ->icon('heroicon-o-arrow-trending-up')
            ->color('warning')
            ->modalHeading('Ajuste masivo de precios')
            ->modalDescription('Aplica a todos los productos del proveedor.')
            ->modalSubmitActionLabel('Aplicar ajuste')
            ->modalWidth('xl')
            ->schema([
                Select::make('supplier_id')
                    ->label('Proveedor')
                    ->options(fn (): array => Supplier::query()
                        ->where('active', true)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->required(fn ($record): bool => blank($fixedSupplierId) && blank($record))
                    ->hidden(fn ($record): bool => filled($fixedSupplierId) || filled($record))
                    ->dehydrated(fn ($record): bool => blank($fixedSupplierId) && blank($record)),
                ...self::adjustmentFields(),
            ])
            ->fillForm(function ($record) use ($fixedSupplierId): array {
                return [
                    'supplier_id' => $fixedSupplierId ?? $record?->id,
                    'percentage' => 30,
                    'mode' => ProductPriceBulkService::MODE_COST_KEEP_MARGIN,
                    'rounding_step' => 0,
                    'rounding_mode' => PriceRounding::MODE_NEAREST,
                ];
            })
            ->action(function (array $data, $record = null) use ($fixedSupplierId): void {
                $supplierId = (int) ($fixedSupplierId ?? $record?->id ?? $data['supplier_id']);
                $percentage = (float) $data['percentage'];
                $mode = $data['mode'];
                $roundingStep = (float) ($data['rounding_step'] ?? 0);
                $roundingMode = $data['rounding_mode'] ?? PriceRounding::MODE_NEAREST;

                $updated = app(ProductPriceBulkService::class)->applyPercentage(
                    Product::query()->where('supplier_id', $supplierId),
                    $percentage,
                    $mode,
                    $roundingStep,
                    $roundingMode,
                );

                if ($updated === 0) {
                    Notification::make()
                        ->title('Sin productos para actualizar')
                        ->body('El proveedor seleccionado no tiene productos asociados.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Precios actualizados')
                    ->body(self::successBody($updated, $percentage, $roundingStep))
                    ->success()
                    ->send();
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('adjustPrices')
            ->label('Ajustar precios')
            ->icon('heroicon-o-arrow-trending-up')
            ->color('warning')
            ->modalHeading('Ajustar precios de productos seleccionados')
            ->modalDescription('Aplica a los productos que seleccionaste, uno o varios.')
            ->modalSubmitActionLabel('Aplicar ajuste')
            ->modalWidth('xl')
            ->schema(self::adjustmentFields())
            ->action(function (Collection $records, array $data): void {
                $percentage = (float) $data['percentage'];
                $roundingStep = (float) ($data['rounding_step'] ?? 0);
                $roundingMode = $data['rounding_mode'] ?? PriceRounding::MODE_NEAREST;

                $updated = app(ProductPriceBulkService::class)->applyPercentage(
                    $records,
                    $percentage,
                    $data['mode'],
                    $roundingStep,
                    $roundingMode,
                );

                Notification::make()
                    ->title('Precios actualizados')
                    ->body(self::successBody($updated, $percentage, $roundingStep))
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @return array<int, Hidden|Radio|TextInput>
     */
    private static function adjustmentFields(): array
    {
        return [
            TextInput::make('percentage')
                ->label('Porcentaje de aumento')
                ->numeric()
                ->required()
                ->default(30)
                ->suffix('%')
                ->minValue(0.01)
                ->maxValue(1000)
                ->step(0.01),
            Radio::make('mode')
                ->label('Qué precios subir')
                ->required()
                ->default(ProductPriceBulkService::MODE_COST_KEEP_MARGIN)
                ->options([
                    ProductPriceBulkService::MODE_COST_KEEP_MARGIN => 'El costo, y recalcular la venta con la misma ganancia %',
                    ProductPriceBulkService::MODE_SALE_ONLY => 'Solo el precio de venta',
                    ProductPriceBulkService::MODE_BOTH => 'El costo y la venta, el mismo porcentaje',
                ])
                ->descriptions([
                    ProductPriceBulkService::MODE_COST_KEEP_MARGIN => 'Sube lo que te cuesta. La venta se arma de nuevo con la ganancia % del producto: no se multiplica el precio de hoy.',
                    ProductPriceBulkService::MODE_SALE_ONLY => 'El costo queda igual. Solo sube lo que cobrás, y la ganancia queda más alta.',
                    ProductPriceBulkService::MODE_BOTH => 'El costo de hoy y la venta de hoy suben el mismo porcentaje.',
                ]),
            Radio::make('rounding_step')
                ->label('Redondear la venta')
                ->options(self::ROUNDING_CHOICES)
                ->descriptions(self::roundingDescriptions())
                ->default(0)
                ->required(),
            Hidden::make('rounding_mode')
                ->default(PriceRounding::MODE_NEAREST),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function roundingDescriptions(): array
    {
        $from = PriceRounding::money(self::EXAMPLE_PRICE);
        $descriptions = [
            0 => 'El precio queda como da la cuenta.',
        ];

        foreach (array_keys(self::ROUNDING_CHOICES) as $step) {
            if ((int) $step === 0) {
                continue;
            }

            $to = PriceRounding::money(PriceRounding::round(
                self::EXAMPLE_PRICE,
                (float) $step,
                PriceRounding::MODE_NEAREST,
            ));

            $descriptions[$step] = "{$from} pasa a {$to}.";
        }

        return $descriptions;
    }

    private static function successBody(int $updated, float $percentage, float $step): string
    {
        $body = "Se actualizaron {$updated} producto(s) con un aumento del {$percentage}%.";

        if ($step < 0.01) {
            return $body;
        }

        $stepLabel = self::ROUNDING_CHOICES[(int) $step] ?? "a \${$step}";

        return $body." Redondeo de venta: {$stepLabel}.";
    }
}
