<?php

namespace App\Filament\Resources\Quotes\Concerns;

use App\Models\Product;

trait SearchesQuoteProducts
{
    public string $quoteProductQuery = '';

    /** @var array<int, array<string, mixed>> */
    public array $quoteSearchResults = [];

    public function updatedQuoteProductQuery(): void
    {
        $query = trim($this->quoteProductQuery);

        if (mb_strlen($query) < 2) {
            $this->quoteSearchResults = [];

            return;
        }

        $this->quoteSearchResults = $this->findQuoteProducts($query);
    }

    public function addQuoteProductFromQuery(): void
    {
        $query = trim($this->quoteProductQuery);

        if ($query === '') {
            return;
        }

        $exact = Product::query()
            ->where('active', true)
            ->where(fn ($builder) => $builder->where('barcode', $query)->orWhere('sku', $query))
            ->first();

        if ($exact) {
            $this->addQuoteProduct($exact->id);

            return;
        }

        if (mb_strlen($query) >= 2 && $this->quoteSearchResults === []) {
            $this->quoteSearchResults = $this->findQuoteProducts($query);
        }

        if (count($this->quoteSearchResults) === 1) {
            $this->addQuoteProduct($this->quoteSearchResults[0]['id']);
        }
    }

    public function addQuoteProduct(int $productId): void
    {
        $product = Product::query()->find($productId);

        if (! $product) {
            return;
        }

        $item = [
            'product_id' => $product->id,
            'description' => $product->name,
            'unit' => $product->unit,
            'quantity' => 1,
            'unit_price' => $product->sale_price,
        ];

        $items = $this->data['items'] ?? [];
        $firstKey = array_key_first($items);

        if (count($items) === 1 && blank($items[$firstKey]['description'] ?? null)) {
            $items[$firstKey] = $item;
        } else {
            $items[(string) str()->uuid()] = $item;
        }

        $this->data['items'] = $items;
        $this->quoteProductQuery = '';
        $this->quoteSearchResults = [];
        $this->dispatch('focus-quote-product-search');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findQuoteProducts(string $query): array
    {
        $words = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return Product::query()
            ->where('active', true)
            ->where(function ($outer) use ($words): void {
                foreach ($words as $word) {
                    $outer->where(fn ($builder) => $builder
                        ->where('name', 'like', "%{$word}%")
                        ->orWhere('sku', 'like', "%{$word}%")
                        ->orWhere('barcode', 'like', "%{$word}%"));
                }
            })
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'sale_price', 'stock', 'unit', 'sku'])
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'sale_price' => $product->sale_price,
                'stock' => Product::formatQuantityWithUnit($product->stock, $product->unit),
                'unit' => Product::unitLabel($product->unit),
                'sku' => $product->sku,
            ])
            ->all();
    }
}
