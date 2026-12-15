<?php

namespace App\Filament\Resources\Sales\RelationManagers;

use App\Filament\Pages\CrearVenta;
use App\Models\Product;
use App\Models\SaleItem;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Productos vendidos';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('product'))
            ->columns([
                TextColumn::make('product_name')
                    ->label('Producto')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('quantity')
                    ->label('Cantidad')
                    ->formatStateUsing(fn ($state, SaleItem $record): string => Product::formatQuantityWithUnit(
                        $state,
                        $record->unit ?: $record->product?->unit,
                    )),
                TextColumn::make('unit_price')
                    ->label('Precio')
                    ->money('ARS'),
                TextColumn::make('subtotal')
                    ->label('Subtotal')
                    ->money('ARS')
                    ->weight('bold'),
            ])
            ->paginated(false)
            ->headerActions([
                // Cambio de productos (devuelve uno y se lleva otro), agregar o devolver:
                // se hace en el POS para usar el escáner y los precios por medio de pago.
                Action::make('modifySale')
                    ->label('Modificar venta')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (): bool => $this->getOwnerRecord()->status === 'completed')
                    ->url(fn (): string => CrearVenta::getUrl(['venta' => $this->getOwnerRecord()->getKey()])),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
