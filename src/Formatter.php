<?php
declare(strict_types=1);

/**
 * Customer-facing stock replies in the branded WhatsApp layout (*bold*, _italic_). Formatting only: quantities
 * arrive already calculated (Net Available), matches arrive already resolved and sorted.
 *
 *   *CRYSTAL FURNITECH*
 *   _Live Stock Availability_
 *   ━━━━━━━━━━━━━━━━━━━━
 *
 *   *Model: CS-156*
 *   6 variants found
 *
 *   ✅ CS-156 (156.3P) — *25*
 *   ❌ CS-156 (156.5 NHDS) — *0*
 *
 *   ━━━━━━━━━━━━━━━━━━━━
 *   🟢 4 Available · 🔴 2 Out of stock
 *   Updated: 11 Dec 2026 | 10:47 AM
 */
final class Formatter
{
    public const MAX_VARIANTS = 20;
    public const UNAVAILABLE = 'Stock information is temporarily unavailable. Please try again shortly.';
    public const EMPTY_INPUT = 'Please send one or more model numbers, separated by commas.';
    public const TIMEZONE = 'Asia/Kolkata';
    private const RULE = '━━━━━━━━━━━━━━━━━━━━';

    /**
     * Quantity as the stock report shows it (rounded to a whole number); 0 or below is Out of stock (shown as 0).
     * @return array{0:int, 1:bool} [shown quantity, in stock]
     */
    public static function quantity(float $net): array
    {
        $shown = (int) round($net);
        return $shown > 0 ? [$shown, true] : [0, false];
    }

    public static function itemLine(string $name, float $net): string
    {
        [$qty, $inStock] = self::quantity($net);
        return ($inStock ? '✅' : '❌') . " $name — *$qty*";
    }

    /** "1 variant", "6 variants". */
    public static function plural(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    /**
     * @param array<int, array> $blocks one per typed model:
     *   ['query' => string, 'type' => 'items', 'family' => bool, 'total' => int, 'lines' => [[name, net], ...]]
     *   ['query' => string, 'type' => 'notfound', 'suggestions' => string[]]
     */
    public static function reply(array $blocks, DateTimeInterface $asOf, ?string $note = null): string
    {
        $out = ['*CRYSTAL FURNITECH*', '_Live Stock Availability_', self::RULE];
        $shownNet = [];                                    // name => net, so a product asked twice counts once
        $prevSingle = false;
        foreach ($blocks as $b) {
            // Single lines (exact matches, not-found lines) follow each other; a variant list stands apart.
            $single = !($b['type'] === 'items' && $b['family']);
            if (!($single && $prevSingle)) {
                $out[] = '';
            }
            $prevSingle = $single;

            if ($b['type'] === 'notfound') {
                $out[] = '⚠️ *' . $b['query'] . '* — not found';
                if ($b['suggestions']) {
                    $out[] = '_Did you mean: ' . implode(', ', $b['suggestions']) . '?_';
                }
                continue;
            }
            foreach ($b['lines'] as [$name, $net]) {
                $shownNet[$name] = $net;
            }
            if (!$b['family']) {
                $out[] = self::itemLine($b['lines'][0][0], $b['lines'][0][1]);
                continue;
            }
            $shown = count($b['lines']);
            $out[] = '*Model: ' . self::modelHeading($b['query'], $b['lines'][0][0]) . '*';
            $out[] = self::plural($b['total'], 'variant', 'variants') . ' found'
                . ($b['total'] > $shown ? " · showing first $shown" : '');
            $out[] = '';
            foreach ($b['lines'] as [$name, $net]) {
                $out[] = self::itemLine($name, $net);
            }
            if ($b['total'] > $shown) {
                $out[] = '_Send a more specific model number to see the rest._';
            }
        }
        if ($note !== null) {
            $out[] = '';
            $out[] = '_' . $note . '_';
        }

        $out[] = '';
        $out[] = self::RULE;
        if ($shownNet) {
            $available = count(array_filter($shownNet, fn($net) => self::quantity((float) $net)[1]));
            $out[] = '🟢 ' . $available . ' Available · 🔴 ' . (count($shownNet) - $available) . ' Out of stock';
        }
        $ist = DateTimeImmutable::createFromInterface($asOf)->setTimezone(new DateTimeZone(self::TIMEZONE));
        $out[] = 'Updated: ' . $ist->format('d M Y | h:i A');
        return implode("\n", $out);
    }

    /**
     * The typed model as the catalogue spells it ("cs-156" -> "CS-156"), taken from the start of the first
     * variant's name; the typed text when the name does not start with it.
     */
    private static function modelHeading(string $query, string $firstName): string
    {
        $want = Catalog::reportKey($query);
        $len = mb_strlen($firstName);
        for ($i = 1; $i <= $len; $i++) {
            $prefix = mb_substr($firstName, 0, $i);
            if (Catalog::reportKey($prefix) === $want) {
                return rtrim($prefix);
            }
        }
        return $query;
    }
}
