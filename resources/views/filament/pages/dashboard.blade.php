<x-filament-panels::page>
    @include('filament.pages.partials.dashboard-styles')

    @php($board = $this->board)

    @if ($board['ready'] ?? false)
        <div class="bp-dash" wire:poll.60s>
            <header class="bp-hero">
                <div class="bp-hero-copy">
                    <p class="bp-kicker">{{ $board['tagline'] }}</p>
                    <h1 class="bp-brand">{{ $board['storeName'] }}</h1>
                    <p class="bp-hello">{{ $board['greeting'] }}, <strong>{{ $board['name'] }}</strong></p>
                    <p class="bp-meta">
                        {{ ucfirst($board['dateLabel']) }}
                        @if ($board['address'] !== '')
                            <span class="bp-where">{{ $board['address'] }}</span>
                        @endif
                    </p>
                </div>

                <div class="bp-hero-side">
                    <a
                        class="bp-ticket {{ $board['register']['open'] ? 'is-open' : 'is-closed' }}"
                        href="{{ $board['register']['url'] }}"
                    >
                        <p class="bp-kicker">Caja</p>
                        <p class="bp-ticket-status">{{ $board['register']['status'] }}</p>
                        <p class="bp-ticket-detail">{{ $board['register']['detail'] }}</p>
                        @if ($board['register']['money'])
                            <p class="bp-ticket-money">{{ $board['register']['money'] }}</p>
                            <p class="bp-ticket-money-label">efectivo esperado</p>
                        @else
                            <span class="bp-ticket-action">Abrir caja</span>
                        @endif
                    </a>

                    <a class="bp-cta" href="{{ $board['links']['sale'] }}">Nueva venta</a>
                </div>
            </header>

            <section class="bp-stats" aria-label="Resumen del día">
                @foreach ($board['stats'] as $stat)
                    <a class="bp-stat is-{{ $stat['tone'] }}" href="{{ $stat['url'] }}">
                        <p class="bp-kicker">{{ $stat['label'] }}</p>
                        <p class="bp-stat-value">{{ $stat['value'] }}</p>
                        <p class="bp-stat-hint">{{ $stat['hint'] }}</p>
                    </a>
                @endforeach
            </section>

            <section class="bp-layout">
                <article class="bp-panel">
                    <div class="bp-panel-head">
                        <h2>Ingresos del local · 14 días</h2>
                        <span class="bp-head-links">
                            <a href="{{ $board['links']['report'] }}">Reporte del mes</a>
                            <a href="{{ $board['links']['sales'] }}">Ver ventas</a>
                        </span>
                    </div>
                    <div class="bp-chart" role="img" aria-label="Ingresos de los últimos 14 días">
                        @foreach ($board['chart'] as $day)
                            <div class="bp-bar {{ $day['isToday'] && $day['total'] > 0 ? 'is-today' : '' }} {{ $day['total'] <= 0 ? 'is-empty' : '' }}">
                                <div class="bp-bar-fill" style="height: {{ $day['height'] }}%" title="{{ $day['money'] }}"></div>
                                <span>{{ $day['number'] }}</span>
                            </div>
                        @endforeach
                    </div>
                    @if ($board['chartQuiet'])
                        <p class="bp-quiet">Sin movimiento en estos días.</p>
                    @endif

                    <div class="bp-mix" aria-hidden="true">
                        @foreach ($board['payments'] as $payment)
                            @if ($payment['share'] > 0)
                                <div class="bp-mix-seg is-{{ $payment['key'] }}" style="width: {{ $payment['share'] }}%"></div>
                            @endif
                        @endforeach
                    </div>
                    <ul class="bp-legend">
                        @foreach ($board['payments'] as $payment)
                            <li>
                                <i class="bp-dot is-{{ $payment['key'] }}"></i>
                                {{ $payment['label'] }}
                                <strong>{{ $payment['money'] }}</strong>
                            </li>
                        @endforeach
                    </ul>
                </article>

                <article class="bp-panel">
                    <div class="bp-panel-head">
                        <h2>Reponer</h2>
                        <a href="{{ $board['links']['products'] }}">Productos</a>
                    </div>
                    <div class="bp-list">
                        @forelse ($board['stock'] as $product)
                            <a class="bp-row bp-stock" href="{{ $product['url'] }}">
                                <span class="bp-avatar">{{ $product['initial'] }}</span>
                                <span>
                                    <p class="bp-row-title">{{ $product['name'] }}</p>
                                    <p class="bp-row-sub">Mínimo {{ $product['min'] }}</p>
                                </span>
                                <p class="bp-stock-qty {{ $product['out'] ? 'is-out' : '' }}">
                                    {{ $product['stock'] }}
                                    <small>stock</small>
                                </p>
                            </a>
                        @empty
                            <p class="bp-empty">Nada por debajo del mínimo.</p>
                        @endforelse
                    </div>
                </article>
            </section>

            <section class="bp-split">
                <article class="bp-panel">
                    <div class="bp-panel-head">
                        <h2>Últimas ventas</h2>
                        <a href="{{ $board['links']['sales'] }}">Ver todas</a>
                    </div>
                    <div class="bp-list">
                        @forelse ($board['sales'] as $sale)
                            <a class="bp-row" href="{{ $sale['url'] }}">
                                <span>
                                    <p class="bp-row-title">
                                        {{ $sale['number'] }}
                                        <span class="bp-pill is-{{ $sale['methodKey'] }}">{{ $sale['method'] }}</span>
                                        @if ($sale['statusKey'] === 'cancelled')
                                            <span class="bp-pill is-cancelled">{{ $sale['status'] }}</span>
                                        @endif
                                    </p>
                                    <p class="bp-row-sub">
                                        {{ $sale['summary'] !== '' ? $sale['summary'] : 'Sin productos' }}
                                        · {{ $sale['seller'] }} · {{ $sale['when'] }}
                                    </p>
                                </span>
                                <p class="bp-row-money">{{ $sale['total'] }}</p>
                            </a>
                        @empty
                            <p class="bp-empty">Todavía no hay ventas cargadas.</p>
                        @endforelse
                    </div>
                </article>

                <article class="bp-panel">
                    <div class="bp-panel-head">
                        <h2>Más vendidos · 30 días</h2>
                        <a href="{{ $board['links']['products'] }}">Catálogo</a>
                    </div>
                    <div class="bp-list">
                        @forelse ($board['products'] as $product)
                            <a class="bp-row bp-product" href="{{ $product['url'] }}">
                                <span class="bp-rank">{{ $product['rank'] }}</span>
                                <span>
                                    <p class="bp-row-title">{{ $product['name'] }}</p>
                                    <p class="bp-row-sub">{{ $product['category'] }} · {{ $product['price'] }}</p>
                                </span>
                                <p class="bp-row-money">{{ $product['units'] }}</p>
                            </a>
                        @empty
                            <p class="bp-empty">Todavía no hay un ranking de este mes.</p>
                        @endforelse
                    </div>
                </article>
            </section>
        </div>
    @endif
</x-filament-panels::page>
