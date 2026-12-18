<?php
declare(strict_types=1);

/** One enquiry: comma-separated models in, reply text out. */
final class StockEnquiry
{
    public const MAX_MODELS = 10;

    public function __construct(private Catalog $catalog, private StockSource $stock)
    {
    }

    /** Models separated by commas (new lines and semicolons are accepted too). */
    public static function parse(string $text): array
    {
        $parts = preg_split('/[,;\r\n]+/', $text) ?: [];
        $parts = array_map(fn($p) => trim(preg_replace('/\s+/', ' ', $p)), $parts);
        return array_values(array_filter($parts, fn($p) => $p !== ''));
    }

    /**
     * Throws when stock cannot be read; the caller must then reply Formatter::UNAVAILABLE.
     * Stock is never guessed or shown as 0 because of an error.
     */
    public function answer(string $text, ?DateTimeInterface $asOf = null): string
    {
        return $this->answerModels(self::parse($text), $asOf);
    }

    /** @param string[] $models model numbers already separated */
    public function answerModels(array $models, ?DateTimeInterface $asOf = null): string
    {
        if (!$models) {
            return Formatter::EMPTY_INPUT;
        }
        $note = null;
        if (count($models) > self::MAX_MODELS) {
            $models = array_slice($models, 0, self::MAX_MODELS);
            $note = 'Only the first ' . self::MAX_MODELS . ' models were checked. Please send the rest separately.';
        }

        $resolved = [];
        $stockKeys = [];
        foreach ($models as $m) {
            $r = $this->catalog->resolve($m);
            if ($r['type'] === 'items') {
                $r['total'] = count($r['keys']);
                $r['keys'] = array_slice($r['keys'], 0, Formatter::MAX_VARIANTS);
                foreach ($r['keys'] as $k) {
                    $stockKeys[] = $this->catalog->item($k)['stockKey'];
                }
            }
            $resolved[] = ['query' => $m] + $r;
        }

        $net = $this->stock->netAvailable($stockKeys);   // one round trip for all models

        $blocks = [];
        foreach ($resolved as $r) {
            if ($r['type'] === 'notfound') {
                $blocks[] = $r;
                continue;
            }
            $lines = [];
            foreach ($r['keys'] as $k) {
                if (!array_key_exists($k, $net)) {
                    throw new RuntimeException("No stock result for $k");
                }
                $lines[] = [$this->catalog->item($k)['name'], $net[$k]];
            }
            $blocks[] = ['query' => $r['query'], 'type' => 'items', 'family' => $r['family'], 'total' => $r['total'], 'lines' => $lines];
        }
        return Formatter::reply($blocks, $asOf ?? new DateTimeImmutable('now'), $note);
    }
}
