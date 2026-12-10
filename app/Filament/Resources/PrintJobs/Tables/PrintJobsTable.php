<?php

namespace App\Filament\Resources\PrintJobs\Tables;

use App\Models\PrintJob;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class PrintJobsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Pedido')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('description')
                    ->label('Etiquetas')
                    ->searchable()
                    ->limit(40),
                TextColumn::make('copies')
                    ->label('Copias')
                    ->alignCenter(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => PrintJob::statusLabel($state))
                    ->color(fn (string $state): string => match ($state) {
                        PrintJob::STATUS_PROCESSING => 'info',
                        PrintJob::STATUS_COMPLETED => 'success',
                        PrintJob::STATUS_FAILED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('error_message')
                    ->label('Error')
                    ->placeholder('—')
                    ->limit(60)
                    ->tooltip(fn (PrintJob $record): ?string => $record->error_message)
                    ->wrap(),
                TextColumn::make('user.name')
                    ->label('Usuario')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('destination')
                    ->label('Destino')
                    ->badge()
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('claimed_at')
                    ->label('Tomado por el agente')
                    ->dateTime('d/m/Y H:i:s')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(PrintJob::STATUS_LABELS),
            ]);
    }
}
