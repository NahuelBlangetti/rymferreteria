<?php

namespace App\Filament\Resources\PrintJobs\Pages;

use App\Filament\Resources\PrintJobs\PrintJobResource;
use Filament\Resources\Pages\ListRecords;

class ListPrintJobs extends ListRecords
{
    protected static string $resource = PrintJobResource::class;

    public function getSubheading(): ?string
    {
        return 'Etiquetas enviadas a la etiquetadora remota. Si un trabajo queda "Imprimiendo" sin terminar, revisá la PC del agente antes de volver a imprimirlo.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
