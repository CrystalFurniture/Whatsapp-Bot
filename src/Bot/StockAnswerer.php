<?php
declare(strict_types=1);

interface StockAnswerer
{
    public function catalog(): Catalog;

    /** @param string[] $models  Throws when stock cannot be read. */
    public function answerModels(array $models): string;
}

/**
 * Stock answers for the long-running worker: the model catalogue is kept in memory and reloaded every
 * 10 minutes (new items appear without a restart); each enquiry opens its own short read-only connection.
 */
final class LiveStockAnswerer implements StockAnswerer
{
    private ?Catalog $catalog = null;
    private int $loadedAt = 0;

    public function __construct(private string $dbConfigFile, private int $catalogTtl = 600)
    {
    }

    public function catalog(): Catalog
    {
        if ($this->catalog === null || time() - $this->loadedAt > $this->catalogTtl) {
            $db = Db::connect(Db::loadConfig($this->dbConfigFile));
            try {
                $this->catalog = Catalog::load($db);
                $this->loadedAt = time();
            } finally {
                $db->close();
            }
        }
        return $this->catalog;
    }

    public function answerModels(array $models): string
    {
        $catalog = $this->catalog();
        $cfg = Db::loadConfig($this->dbConfigFile);
        $db = Db::connect($cfg);
        try {
            $db2 = Db::connect($cfg);          // second connection: both stock views are read at once
            try {
                return (new StockEnquiry($catalog, new StockReader($db, $db2)))->answerModels($models);
            } finally {
                $db2->close();
            }
        } finally {
            $db->close();
        }
    }
}
