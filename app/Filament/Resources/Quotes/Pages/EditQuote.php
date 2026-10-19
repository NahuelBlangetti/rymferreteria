<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Resources\Quotes\Concerns\SearchesQuoteProducts;
use App\Filament\Resources\Quotes\QuoteResource;
use Filament\Resources\Pages\EditRecord;

class EditQuote extends EditRecord
{
    use SearchesQuoteProducts;

    protected static string $resource = QuoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            QuoteResource::pdfAction(),
        ];
    }
}
