<x-filament-panels::page>
    @include('filament.pages.partials.dashboard-styles')

    @php($report = $this->report)

    <style>
        .bp-report-tools {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.6rem;
            margin-bottom: 0.9rem;
        }

        .bp-report-tools select,
        .bp-report-tools button {
            height: 2.5rem;
            border-radius: 0.7rem;
            border: 1px solid var(--bp-line);
            background: var(--bp-card);
            color: var(--bp-ink);
            padding: 0 0.8rem;
            font: inherit;
        }

        .bp-report-tools button:disabled {
            opacity: 0.45;
        }

        .bp-report-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.92rem;
        }

        .bp-report-table th,
        .bp-report-table td {
            padding: 0.55rem 0.2rem;
            border-bottom: 1px solid var(--bp-line);
            text-align: left;
            vertical-align: baseline;
        }

        .bp-report-table th {
            color: var(--bp-dim);
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .bp-report-table td:not(:first-child),
        .bp-report-table th:not(:first-child) {
            text-align: right;
        }

        .bp-report-note {
            margin: 0 0 0.9rem;
            color: var(--bp-muted);
        }

        .bp-report-chart {
            height: 140px;
        }
    </style>

    <div class="bp-dash">
        <div class="bp-report-tools">
            <button type="button" wire:click="shiftMonth(-1)">Mes anterior</button>
            <select wire:model.live="month" aria-label="Mes del reporte">
                @foreach ($this->monthOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <button type="button" wire:click="shiftMonth(1)" @disabled($this->month === array_key_first($this->monthOptions))>
                Mes siguiente
            </button>
        </div>

        <section class="bp-stats" aria-label="Resultado de {{ $report['label'] }}">
            <div class="bp-stat">
                <p class="bp-kicker">Vendido</p>
                <p class="bp-stat-value">{{ $this->money($report['revenue']) }}</p>
                <p class="bp-stat-hint">{{ $this->deltaLabel($report['revenue_delta']) }}</p>
            </div>
            <div class="bp-stat is-ok">
                <p class="bp-kicker">Ganancia bruta</p>
                <p class="bp-stat-value">{{ $this->money($report['profit']) }}</p>
                <p class="bp-stat-hint">Costo {{ $this->money($report['cost']) }}</p>
            </div>
            <div class="bp-stat is-cyan">
                <p class="bp-kicker">Margen</p>
                <p class="bp-stat-value">{{ number_format($report['margin'], 0, ',', '.') }}%</p>
                <p class="bp-stat-hint">{{ $this->deltaLabel($report['profit_delta']) }}</p>
            </div>
            <div class="bp-stat is-flat">
                <p class="bp-kicker">Tickets</p>
                <p class="bp-stat-value">{{ $report['tickets'] }}</p>
                <p class="bp-stat-hint">
                    Promedio {{ $this->money($report['average_ticket']) }}
                    · descuentos {{ $this->money($report['discounts']) }}
                </p>
            </div>
        </section>

        @if ($report['unknown_units'] > 0)
            <p class="bp-report-note" style="margin-top: 0.9rem;">
                {{ $this->qty($report['unknown_units']) }} cantidades se vendieron sin costo cargado
                ({{ $this->money($report['unknown_revenue']) }}). Esa ganancia está inflada hasta que carguen el costo.
            </p>
        @endif

        <section class="bp-layout" style="margin-top: 0.9rem;">
            <article class="bp-panel">
                <div class="bp-panel-head">
                    <h2>Días de {{ $report['label'] }}</h2>
                </div>
                <div
                    class="bp-chart bp-report-chart"
                    style="grid-template-columns: repeat({{ max(1, count($report['days'])) }}, minmax(0, 1fr));"
                    role="img"
                    aria-label="Ventas por día"
                >
                    @foreach ($report['days'] as $day)
                        <div class="bp-bar {{ $day['total'] <= 0 ? 'is-empty' : '' }}">
                            <div class="bp-bar-fill" style="height: {{ $day['height'] }}%" title="{{ $this->money($day['total']) }}"></div>
                            <span>{{ $day['number'] }}</span>
                        </div>
                    @endforeach
                </div>
                <ul class="bp-legend">
                    @foreach ($report['payments'] as $payment)
                        <li>
                            <i class="bp-dot is-{{ $payment['key'] }}"></i>
                            {{ $payment['label'] }}
                            <strong>{{ $this->money($payment['total']) }}</strong>
                        </li>
                    @endforeach
                </ul>
            </article>

            <article class="bp-panel">
                <div class="bp-panel-head">
                    <h2>Meses con ventas</h2>
                </div>
                <table class="bp-report-table">
                    <thead>
                        <tr>
                            <th>Mes</th>
                            <th>Vendido</th>
                            <th>Ganancia</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['trend'] as $point)
                            <tr>
                                <td>{{ $point['label'] }}</td>
                                <td>{{ $this->money($point['revenue']) }}</td>
                                <td>{{ $this->money($point['profit']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </article>
        </section>

        <section class="bp-split" style="margin-top: 0.9rem;">
            <article class="bp-panel">
                <div class="bp-panel-head">
                    <h2>Por categoría</h2>
                </div>
                @if ($report['categories'] === [])
                    <p class="bp-empty">No hubo ventas en este mes.</p>
                @else
                    <table class="bp-report-table">
                        <thead>
                            <tr>
                                <th>Categoría</th>
                                <th>Unid.</th>
                                <th>Vendido</th>
                                <th>Ganancia</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['categories'] as $category)
                                <tr>
                                    <td>{{ $category['name'] }}</td>
                                    <td>{{ $this->qty($category['units']) }}</td>
                                    <td>{{ $this->money($category['revenue']) }}</td>
                                    <td>{{ $this->money($category['profit']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </article>

            <article class="bp-panel">
                <div class="bp-panel-head">
                    <h2>Productos vendidos</h2>
                </div>
                @if ($report['products'] === [])
                    <p class="bp-empty">No hubo ventas en este mes.</p>
                @else
                    <table class="bp-report-table">
                        <thead>
                            <tr>
                                <th>Producto</th>
                                <th>Unid.</th>
                                <th>Ganancia</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['products'] as $product)
                                <tr>
                                    <td>
                                        {{ $product['name'] }}
                                        @unless ($product['known'])
                                            <span class="bp-pill is-cancelled">sin costo</span>
                                        @endunless
                                    </td>
                                    <td>{{ $this->qty($product['units']) }}</td>
                                    <td>{{ $this->money($product['profit']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </article>
        </section>

        <section class="bp-split" style="margin-top: 0.9rem;">
            <article class="bp-panel">
                <div class="bp-panel-head">
                    <h2>Caja del mes</h2>
                </div>
                <p class="bp-report-note">
                    {{ $report['cash']['closings'] }} cierres
                    · diferencia {{ $this->money($report['cash']['difference'], true) }}
                    · ingresos {{ $this->money($report['cash']['incomes'], true) }}
                    · egresos {{ $this->money($report['cash']['expenses'], true) }}
                </p>
                @if ($report['cash']['expense_rows'] === [])
                    <p class="bp-empty">No hay egresos anotados en la caja.</p>
                @else
                    <div class="bp-list">
                        @foreach ($report['cash']['expense_rows'] as $expense)
                            <div class="bp-row">
                                <span>
                                    <p class="bp-row-title">{{ $expense['description'] }}</p>
                                    <p class="bp-row-sub">{{ $expense['when'] }}</p>
                                </span>
                                <p class="bp-row-money">{{ $this->money($expense['amount'], true) }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif
            </article>

            <article class="bp-panel">
                <div class="bp-panel-head">
                    <h2>Vendidos sin costo</h2>
                </div>
                @if ($report['unknown_products'] === [])
                    <p class="bp-empty">Todos los productos vendidos tienen costo.</p>
                @else
                    <div class="bp-list">
                        @foreach ($report['unknown_products'] as $product)
                            <div class="bp-row">
                                <span>
                                    <p class="bp-row-title">{{ $product['name'] }}</p>
                                    <p class="bp-row-sub">{{ $this->qty($product['units']) }}</p>
                                </span>
                                <p class="bp-row-money">{{ $this->money($product['revenue']) }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif
            </article>
        </section>
    </div>
</x-filament-panels::page>
