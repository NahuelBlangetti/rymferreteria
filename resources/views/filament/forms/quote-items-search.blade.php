<div class="mb-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
    <p class="text-sm font-semibold text-gray-950 dark:text-white">Buscar en el catálogo</p>
    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
        Agrega el producto al presupuesto. No descuenta stock.
    </p>
    <div class="mt-3 flex flex-col gap-2 sm:flex-row">
        <input
            wire:model.live.debounce.300ms="quoteProductQuery"
            wire:keydown.enter.prevent="addQuoteProductFromQuery"
            type="text"
            placeholder="Nombre, SKU o código de barras"
            autocomplete="off"
            x-on:focus-quote-product-search.window="$nextTick(() => $el.focus())"
            class="fi-input block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/15 dark:bg-white/5 dark:text-white"
        />
        <button
            wire:click="addQuoteProductFromQuery"
            type="button"
            class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white"
        >
            Agregar
        </button>
    </div>
    @if (count($livewire->quoteSearchResults) > 0)
        <div class="mt-3 divide-y divide-gray-100 overflow-hidden rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10">
            @foreach ($livewire->quoteSearchResults as $product)
                <button
                    wire:click="addQuoteProduct({{ $product['id'] }})"
                    type="button"
                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-gray-50 dark:hover:bg-white/5"
                >
                    <span>
                        <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $product['name'] }}</span>
                        <span class="text-xs text-gray-500">Stock {{ $product['stock'] }} · {{ $product['unit'] }}</span>
                    </span>
                    <span class="text-sm font-semibold text-primary-600">${{ number_format($product['sale_price'], 2, ',', '.') }}</span>
                </button>
            @endforeach
        </div>
    @endif
</div>
