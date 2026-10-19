<?php

namespace App\Filament\Resources\Quotes;

use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Models\Product;
use App\Models\Quote;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QuoteResource extends Resource
{
    protected static ?string $model = Quote::class;

    protected static ?string $slug = 'presupuestos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Presupuestos';

    protected static ?string $modelLabel = 'presupuesto';

    protected static ?string $pluralModelLabel = 'presupuestos';

    protected static string|\UnitEnum|null $navigationGroup = 'Operaciones';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Cliente')->columns(2)->schema([
                Select::make('customer_id')
                    ->label('Cliente')
                    ->relationship('customer', 'name')
                    ->searchable(['name', 'phone'])
                    ->required()
                    ->createOptionForm([
                        TextInput::make('name')->label('Nombre')->required()->maxLength(255),
                        TextInput::make('phone')->label('Teléfono')->tel()->required()->maxLength(255),
                    ]),
                DatePicker::make('valid_until')->label('Válido hasta')->native(false),
            ]),
            Section::make('Detalle')->schema([
                View::make('filament.forms.quote-items-search')
                    ->viewData(fn ($livewire): array => ['livewire' => $livewire]),
                Repeater::make('items')
                    ->label('Conceptos')
                    ->minItems(1)
                    ->defaultItems(1)
                    ->addActionLabel('Agregar concepto')
                    ->reorderable(false)
                    ->columns(12)
                    ->live()
                    ->schema([
                        Hidden::make('product_id'),
                        Hidden::make('unit')->default('unidad'),
                        TextInput::make('description')->label('Descripción')->required()->maxLength(255)->columnSpan(6),
                        TextInput::make('quantity')
                            ->label('Cantidad')
                            ->numeric()
                            ->step(0.001)
                            ->minValue(0.001)
                            ->default(1)
                            ->required()
                            ->live(onBlur: true)
                            ->suffix(fn (Get $get): string => Product::unitSuffix($get('unit')) ?: 'u.')
                            ->columnSpan(2),
                        TextInput::make('unit_price')
                            ->label('Precio')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->prefix('$')
                            ->required()
                            ->live(onBlur: true)
                            ->columnSpan(2),
                        TextEntry::make('subtotal')
                            ->label('Subtotal')
                            ->columnSpan(2)
                            ->state(fn (Get $get): string => '$ '.number_format(Quote::lineTotal([
                                'quantity' => $get('quantity'),
                                'unit_price' => $get('unit_price'),
                            ]), 2, ',', '.')),
                    ]),
                TextEntry::make('total_preview')
                    ->label('Total')
                    ->state(fn (Get $get): string => '$ '.number_format(
                        collect($get('items') ?? [])->sum(fn (array $item): float => Quote::lineTotal($item)),
                        2,
                        ',',
                        '.',
                    )),
                Textarea::make('notes')
                    ->label('Observaciones')
                    ->rows(3)
                    ->helperText('Salen en el PDF que se le entrega al cliente.'),
            ]),
        ]);
    }

    public static function pdfAction(): Action
    {
        return Action::make('pdf')
            ->label('Descargar PDF')
            ->icon('heroicon-o-arrow-down-tray')
            ->action(fn (Quote $record): StreamedResponse => static::downloadPdf($record));
    }

    public static function downloadPdf(Quote $quote): StreamedResponse
    {
        $pdf = Pdf::loadView('pdf.quote', [
            'quote' => $quote,
            'store' => config('store'),
        ])->setPaper('a4', 'portrait');

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, $quote->quote_number.'.pdf');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('quote_number')->label('N°')->state(fn (Quote $record): string => $record->quote_number),
                TextColumn::make('customer_name')->label('Cliente')->searchable(),
                TextColumn::make('created_at')->label('Fecha')->date('d/m/Y')->sortable(),
                TextColumn::make('valid_until')->label('Válido hasta')->date('d/m/Y')->placeholder('Sin fecha'),
                TextColumn::make('total')->label('Total')->state(fn (Quote $record): string => '$ '.number_format($record->total, 2, ',', '.')),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                static::pdfAction(),
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuotes::route('/'),
            'create' => CreateQuote::route('/create'),
            'edit' => EditQuote::route('/{record}/edit'),
        ];
    }
}
