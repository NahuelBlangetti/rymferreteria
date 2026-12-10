<?php

namespace App\Services\Labels;

use App\Models\Product;
use App\Support\ProductBarcode;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Etiqueta autoadhesiva en ZPL II para la etiquetadora térmica de la PC
 * remota (SCH-TEC 410B, que emula ZPL). Con la configuración por defecto
 * mide 50 × 30 mm a 203 dpi = 400 × 240 puntos (ver
 * config/services.php → print_agent.labels).
 *
 * Distribución (de arriba hacia abajo): nombre en hasta 2 líneas, precio
 * en grande, código de barras Code 128 y el código en texto debajo. Las
 * copias van en el mismo ZPL (^PQ): el print-agent lo envía una sola vez.
 */
class ProductLabelZplBuilder
{
    /**
     * Ancho promedio de un carácter de la fuente 0 (CG Triumvirate Bold
     * Condensed) en proporción a su ancho nominal. Es conservador para
     * nombres en mayúsculas, que son los más anchos: si el texto no entra
     * en el ^FB, la impresora lo superpone en la última línea.
     */
    private const FONT0_CHAR_WIDTH = 0.62;

    private const NAME_MAX_LINES = 2;

    /** Zona de silencio mínima de Code 128 a cada lado, en módulos. */
    private const QUIET_ZONE_MODULES = 10;

    private readonly float $widthMm;

    private readonly float $heightMm;

    private readonly int $dpi;

    private readonly int $widthDots;

    private readonly int $heightDots;

    /**
     * @param  array{width_mm?: float|int, height_mm?: float|int, dpi?: int}|null  $media
     */
    public function __construct(?array $media = null)
    {
        $media ??= (array) config('services.print_agent.labels', []);

        $this->widthMm = (float) ($media['width_mm'] ?? 50);
        $this->heightMm = (float) ($media['height_mm'] ?? 30);
        $this->dpi = (int) ($media['dpi'] ?? 203);

        if ($this->widthMm <= 0 || $this->heightMm <= 0 || $this->dpi <= 0) {
            throw new InvalidArgumentException('El ancho, el alto y la resolución de la etiqueta deben ser mayores a cero.');
        }

        $this->widthDots = $this->dots($this->widthMm);
        $this->heightDots = $this->dots($this->heightMm);
    }

    /**
     * @return array{width_mm: float, height_mm: float, dpi: int, width_dots: int, height_dots: int}
     */
    public function media(): array
    {
        return [
            'width_mm' => $this->widthMm,
            'height_mm' => $this->heightMm,
            'dpi' => $this->dpi,
            'width_dots' => $this->widthDots,
            'height_dots' => $this->heightDots,
        ];
    }

    public function build(Product $product, int $copies = 1): string
    {
        if (blank($product->barcode)) {
            throw new InvalidArgumentException("El producto \"{$product->name}\" no tiene código de barras asignado.");
        }

        if ($error = ProductBarcode::errorMessage($product->barcode, $product->id)) {
            throw new InvalidArgumentException("\"{$product->name}\": {$error}");
        }

        $code = (string) ProductBarcode::normalize($product->barcode);
        $copies = max(1, $copies);

        $margin = $this->dots(2);
        $contentWidth = $this->widthDots - (2 * $margin);

        // Nombre: hasta 2 líneas. El precio queda siempre a la misma altura
        // aunque el nombre ocupe una sola, para que todas las etiquetas se
        // vean iguales en la góndola.
        $nameHeight = $this->dots(3);
        $nameWidth = (int) round($nameHeight * 0.85);
        $lineGap = $this->dots(0.25);
        $nameTop = $this->dots(1.25);

        $priceTop = $nameTop + (self::NAME_MAX_LINES * ($nameHeight + $lineGap)) + $lineGap;
        $priceHeight = $this->dots(5.5);
        $price = '$ '.number_format((float) $product->sale_price, 2, ',', '.');
        $priceWidth = $this->fitFontWidth($price, (int) round($priceHeight * 0.9), $contentWidth);

        $codeTextHeight = $this->dots(2.5);
        $codeTextTop = $this->heightDots - $this->dots(2) - $codeTextHeight;
        $barcodeTop = $priceTop + $priceHeight + $this->dots(0.75);
        $barcodeHeight = $codeTextTop - $this->dots(0.5) - $barcodeTop;

        if ($barcodeHeight < $this->dots(6)) {
            throw new InvalidArgumentException('La etiqueta configurada es demasiado baja para que el código de barras se pueda escanear.');
        }

        [$module, $barcodeX] = $this->barcodeGeometry($code);

        $zpl = [
            '^XA',
            '^CI0',
            "^PW{$this->widthDots}",
            "^LL{$this->heightDots}",
            '^LH0,0',
        ];

        $nameChars = (int) floor($contentWidth / (self::FONT0_CHAR_WIDTH * $nameWidth));
        $y = $nameTop;

        foreach ($this->wrap($this->sanitize((string) $product->name), $nameChars, self::NAME_MAX_LINES) as $line) {
            $zpl[] = $this->textField($margin, $y, $contentWidth, $nameHeight, $nameWidth, $line);
            $y += $nameHeight + $lineGap;
        }

        $zpl[] = $this->textField($margin, $priceTop, $contentWidth, $priceHeight, $priceWidth, $price);

        // Code 128 sin códigos de invocación (>;, >:): arranca en el
        // subconjunto B y codifica exactamente lo guardado en la base, que
        // es lo que busca el escáner en la venta. Es el modo más compatible
        // con impresoras que emulan ZPL, y su ancho se puede calcular para
        // centrarlo. La leyenda va aparte (sin la línea de interpretación
        // de ^BC) para controlar su tamaño y centrado.
        $zpl[] = "^BY{$module},2,{$barcodeHeight}";
        $zpl[] = "^FO{$barcodeX},{$barcodeTop}^BCN,{$barcodeHeight},N,N,N^FD{$code}^FS";

        $zpl[] = $this->textField($margin, $codeTextTop, $contentWidth, $codeTextHeight, $codeTextHeight, $code);

        $zpl[] = "^PQ{$copies}";
        $zpl[] = '^XZ';

        return implode("\n", $zpl)."\n";
    }

    /**
     * @param  iterable<array{0: Product, 1: int}>  $items
     */
    public function buildMany(iterable $items): string
    {
        $zpl = '';

        foreach ($items as [$product, $copies]) {
            $zpl .= $this->build($product, $copies);
        }

        return $zpl;
    }

    /**
     * Texto apto para un campo ZPL, ya escapado. ^FH hace que "_XX" se lea
     * como un byte en hexadecimal: así ^, ~ y _ del nombre llegan como
     * texto y no como comandos.
     */
    public static function escapeFieldData(string $text): string
    {
        return strtr($text, ['_' => '_5F', '^' => '_5E', '~' => '_7E']);
    }

    /**
     * La etiqueta usa ^CI0 (ASCII): las tildes y la ñ se transliteran, como
     * en los tickets ESC/POS. Una barra invertida se reemplaza porque "\&"
     * es un salto de línea dentro de ^FB.
     */
    private function sanitize(string $text): string
    {
        $text = Str::ascii($text);
        $text = str_replace('\\', '/', $text);
        $text = (string) preg_replace('/\s+/', ' ', $text);
        $text = (string) preg_replace('/[^\x20-\x7E]/', '', $text);

        return trim($text);
    }

    private function textField(int $x, int $y, int $width, int $fontHeight, int $fontWidth, string $text): string
    {
        $data = self::escapeFieldData($this->sanitize($text));

        return "^FO{$x},{$y}^A0N,{$fontHeight},{$fontWidth}^FB{$width},1,0,C^FH^FD{$data}^FS";
    }

    /**
     * Achica el ancho de la fuente si el texto (p. ej. un precio de 8
     * cifras) no entra en una línea.
     */
    private function fitFontWidth(string $text, int $fontWidth, int $available): int
    {
        $estimated = strlen($text) * self::FONT0_CHAR_WIDTH * $fontWidth;

        if ($estimated <= $available) {
            return $fontWidth;
        }

        return max(1, (int) floor($available / (strlen($text) * self::FONT0_CHAR_WIDTH)));
    }

    /**
     * Code 128 B: inicio (11) + 11 por carácter + verificador (11) + fin
     * (13). Elige el módulo más ancho, entre 0,375 mm y 0,25 mm, con el que
     * el código y sus zonas de silencio entran en la etiqueta. Menos de
     * 0,25 mm (1 punto a 203 dpi) no se lee bien en papel térmico.
     *
     * @return array{0: int, 1: int} [ancho de módulo en puntos, posición X]
     */
    private function barcodeGeometry(string $code): array
    {
        if (! preg_match('/^[\x20-\x7E]+$/', $code) || strpbrk($code, '^~>') !== false) {
            throw new InvalidArgumentException("El código \"{$code}\" tiene caracteres que no se pueden imprimir en Code 128.");
        }

        $modules = (11 * strlen($code)) + 35;
        $maxModule = max(1, $this->dots(0.375));
        $minModule = max(1, $this->dots(0.25));

        for ($module = $maxModule; $module >= $minModule; $module--) {
            if (($modules + (2 * self::QUIET_ZONE_MODULES)) * $module <= $this->widthDots) {
                return [$module, intdiv($this->widthDots - ($modules * $module), 2)];
            }
        }

        throw new InvalidArgumentException("El código \"{$code}\" es demasiado largo para una etiqueta de {$this->widthMm} mm.");
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, int $maxChars, int $maxLines): array
    {
        $maxChars = max(4, $maxChars);
        $lines = [];
        $current = '';

        foreach (explode(' ', $text) as $word) {
            if ($word === '') {
                continue;
            }

            while (strlen($word) > $maxChars) {
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }

                $lines[] = substr($word, 0, $maxChars);
                $word = substr($word, $maxChars);
            }

            $candidate = $current === '' ? $word : "{$current} {$word}";

            if (strlen($candidate) > $maxChars) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $lines[$maxLines - 1] = rtrim(substr($lines[$maxLines - 1], 0, $maxChars - 3)).'...';
        }

        return $lines === [] ? [''] : $lines;
    }

    private function dots(float $mm): int
    {
        return (int) round($mm * $this->dpi / 25.4);
    }
}
