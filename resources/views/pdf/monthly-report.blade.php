<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: Helvetica, Arial, sans-serif; color: #1f2937; font-size: 11px; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        h2 { font-size: 13px; margin: 18px 0 6px; }
        p { margin: 0; color: #6b7280; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th { background: #1f2937; color: #fff; text-align: left; padding: 6px 8px; font-size: 10px; }
        td { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; }
        td.num, th.num { text-align: right; }
        .cards td { border: 1px solid #e5e7eb; width: 25%; }
        .cards strong { display: block; font-size: 14px; color: #111827; margin-top: 2px; }
    </style>
</head>
<body>
    @php
        $money = fn (float $amount, bool $decimals = false): string => '$ '.number_format($amount, $decimals ? 2 : 0, ',', '.');
        $qty = fn (float|int $amount): string => \App\Models\Product::formatQuantity($amount);
    @endphp

    <h1>{{ $storeName }}</h1>
    <p>Reporte mensual · {{ $report['label'] }} · generado {{ $generatedAt->format('d/m/Y H:i') }}</p>
    <p>Ganancia bruta = vendido menos el costo del producto al momento de la venta. No incluye alquiler ni sueldos.</p>

    <table class="cards">
        <tr>
            <td>Vendido<strong>{{ $money($report['revenue']) }}</strong></td>
            <td>Ganancia bruta<strong>{{ $money($report['profit']) }}</strong></td>
            <td>Margen<strong>{{ number_format($report['margin'], 0, ',', '.') }}%</strong></td>
            <td>Tickets<strong>{{ $report['tickets'] }}</strong></td>
        </tr>
    </table>

    <h2>Cobros</h2>
    <table>
        <thead>
            <tr>
                <th>Medio</th>
                <th class="num">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report['payments'] as $payment)
                <tr>
                    <td>{{ $payment['label'] }}</td>
                    <td class="num">{{ $money($payment['total']) }}</td>
                </tr>
            @endforeach
            <tr>
                <td>Descuentos</td>
                <td class="num">{{ $money($report['discounts']) }}</td>
            </tr>
            <tr>
                <td>Costo de lo vendido</td>
                <td class="num">{{ $money($report['cost']) }}</td>
            </tr>
        </tbody>
    </table>

    <h2>Por categoría</h2>
    <table>
        <thead>
            <tr>
                <th>Categoría</th>
                <th class="num">Unid.</th>
                <th class="num">Vendido</th>
                <th class="num">Ganancia</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['categories'] as $category)
                <tr>
                    <td>{{ $category['name'] }}</td>
                    <td class="num">{{ $qty($category['units']) }}</td>
                    <td class="num">{{ $money($category['revenue']) }}</td>
                    <td class="num">{{ $money($category['profit']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4">No hubo ventas en este mes.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Productos vendidos</h2>
    <table>
        <thead>
            <tr>
                <th>Producto</th>
                <th class="num">Unid.</th>
                <th class="num">Ganancia</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['products'] as $product)
                <tr>
                    <td>{{ $product['name'] }}{{ $product['known'] ? '' : ' (sin costo)' }}</td>
                    <td class="num">{{ $qty($product['units']) }}</td>
                    <td class="num">{{ $money($product['profit']) }}</td>
                </tr>
            @empty
                <tr><td colspan="3">No hubo ventas en este mes.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Caja</h2>
    <p>
        {{ $report['cash']['closings'] }} cierres ·
        diferencia {{ $money($report['cash']['difference'], true) }} ·
        ingresos {{ $money($report['cash']['incomes'], true) }} ·
        egresos {{ $money($report['cash']['expenses'], true) }}
    </p>
    @if ($report['unknown_units'] > 0)
        <p style="margin-top: 8px; color: #9a3412;">
            {{ $qty($report['unknown_units']) }} cantidades sin costo cargado ({{ $money($report['unknown_revenue']) }}).
        </p>
    @endif
</body>
</html>
