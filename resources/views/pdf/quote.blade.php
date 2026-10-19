<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #1f2937; font-size: 12px; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        p { margin: 0 0 4px; color: #4b5563; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th { background: #1f2937; color: #fff; text-align: left; padding: 6px 8px; font-size: 10px; }
        td { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; }
        td.num, th.num { text-align: right; }
        .total { margin-top: 12px; text-align: right; font-size: 14px; }
    </style>
</head>
<body>
    <h1>{{ $store['name'] ?? 'Presupuesto' }}</h1>
    <p>{{ $quote->quote_number }} · {{ $quote->created_at?->format('d/m/Y') }}</p>
    <p>Cliente: {{ $quote->customer_name }}@if ($quote->customer_phone) · {{ $quote->customer_phone }}@endif</p>
    @if ($quote->valid_until)
        <p>Válido hasta {{ $quote->valid_until->format('d/m/Y') }}</p>
    @endif

    <table>
        <thead>
            <tr>
                <th>Descripción</th>
                <th class="num">Cantidad</th>
                <th class="num">Precio</th>
                <th class="num">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($quote->items ?? [] as $item)
                <tr>
                    <td>{{ $item['description'] ?? '' }}</td>
                    <td class="num">{{ \App\Models\Product::formatQuantityWithUnit($item['quantity'] ?? 0, $item['unit'] ?? null) }}</td>
                    <td class="num">$ {{ number_format((float) ($item['unit_price'] ?? 0), 2, ',', '.') }}</td>
                    <td class="num">$ {{ number_format(\App\Models\Quote::lineTotal($item), 2, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="total"><strong>Total $ {{ number_format($quote->total, 2, ',', '.') }}</strong></p>

    @if ($quote->notes)
        <p style="margin-top: 16px;">{{ $quote->notes }}</p>
    @endif
    <p style="margin-top: 18px;">Este presupuesto no reserva stock.</p>
</body>
</html>
