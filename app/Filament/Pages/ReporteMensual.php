<?php

namespace App\Filament\Pages;

use App\Models\Product;
use App\Services\Reports\MonthlyReportBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Computed;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReporteMensual extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Reporte mensual';

    protected static ?string $title = 'Reporte mensual';

    protected static ?string $slug = 'reporte-mensual';

    protected static string|\UnitEnum|null $navigationGroup = 'Operaciones';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.reporte-mensual';

    protected Width|string|null $maxContentWidth = Width::Full;

    public string $month = '';

    public function getSubheading(): ?string
    {
        return 'Ventas del mostrador, costo de lo vendido y ganancia bruta. No incluye alquiler ni sueldos.';
    }

    /**
     * @return array<string>
     */
    public function getPageClasses(): array
    {
        return ['bp-dashboard-page'];
    }

    public function mount(): void
    {
        $requested = request()->query('month');
        $parsed = is_string($requested) ? Carbon::createFromFormat('!Y-m', $requested) : false;
        $candidate = $parsed instanceof Carbon ? $parsed->format('Y-m') : now()->format('Y-m');

        if ($candidate > now()->format('Y-m')) {
            $candidate = now()->format('Y-m');
        }

        $available = array_keys($this->monthOptions());
        $this->month = in_array($candidate, $available, true)
            ? $candidate
            : ($available[0] ?? now()->format('Y-m'));
    }

    public function shiftMonth(int $delta): void
    {
        $months = array_keys($this->monthOptions());
        $index = array_search($this->month, $months, true);

        if ($index === false) {
            return;
        }

        $next = $months[$index - $delta] ?? null;

        if (! is_string($next)) {
            return;
        }

        $this->month = $next;
        unset($this->report);
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function monthOptions(): array
    {
        $months = app(MonthlyReportBuilder::class)->monthsWithSales();

        if ($months === []) {
            $current = now()->startOfMonth();

            return [$current->format('Y-m') => ucfirst($current->locale('es')->isoFormat('MMMM YYYY'))];
        }

        $options = [];

        foreach ($months as $ym) {
            $date = Carbon::createFromFormat('!Y-m', $ym);
            $options[$ym] = ucfirst($date->locale('es')->isoFormat('MMMM YYYY'));
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function report(): array
    {
        $month = Carbon::createFromFormat('!Y-m', $this->month);

        if (! $month instanceof Carbon || $month->greaterThan(now()->startOfMonth())) {
            $month = now()->startOfMonth();
        }

        return app(MonthlyReportBuilder::class)->build($month->startOfMonth());
    }

    public function money(float $amount, bool $decimals = false): string
    {
        return '$ '.number_format($amount, $decimals ? 2 : 0, ',', '.');
    }

    public function qty(float|int|string $amount): string
    {
        return Product::formatQuantity($amount);
    }

    public function deltaLabel(?int $delta): string
    {
        if ($delta === null) {
            return 'sin mes anterior';
        }

        return ($delta > 0 ? '+' : '').$delta.'% vs '.$this->report['previous_label'];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')
                ->label('Descargar PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn (): StreamedResponse => $this->downloadPdf()),
        ];
    }

    public function downloadPdf(): StreamedResponse
    {
        $report = $this->report;
        $pdf = Pdf::loadView('pdf.monthly-report', [
            'report' => $report,
            'storeName' => config('store.name'),
            'generatedAt' => now(),
        ])->setPaper('a4', 'portrait');

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, 'reporte-'.$report['month'].'.pdf');
    }
}
