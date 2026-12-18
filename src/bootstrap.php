<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Kolkata');

const APP_ROOT = __DIR__ . '/..';
const DB_CONFIG_FILE = APP_ROOT . '/config/db.php';
const ERROR_LOG_FILE = APP_ROOT . '/logs/enquiry-error.log';
const WA_CONFIG_FILE = APP_ROOT . '/config/whatsapp.php';
const BOT_STORE_FILE = APP_ROOT . '/data/bot.sqlite';

require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/StockReader.php';
require_once __DIR__ . '/Formatter.php';
require_once __DIR__ . '/StockEnquiry.php';
require_once __DIR__ . '/WhatsApp/Signature.php';
require_once __DIR__ . '/WhatsApp/WebhookParser.php';
require_once __DIR__ . '/WhatsApp/CloudApiClient.php';
require_once __DIR__ . '/WhatsApp/WhatsAppConfig.php';
require_once __DIR__ . '/Store/BotStore.php';
require_once __DIR__ . '/Bot/MessageInterpreter.php';
require_once __DIR__ . '/Bot/Replies.php';
require_once __DIR__ . '/Bot/StockAnswerer.php';
require_once __DIR__ . '/Bot/BotProcessor.php';
require_once __DIR__ . '/Bot/SenderImport.php';

/** Answer an enquiry end to end. Any failure gives the "unavailable" reply and is logged; it is never shown as 0. */
function stock_enquiry_answer(string $text, string $configFile = DB_CONFIG_FILE): string
{
    if (StockEnquiry::parse($text) === []) {
        return Formatter::EMPTY_INPUT;
    }
    try {
        $cfg = Db::loadConfig($configFile);
        $db = Db::connect($cfg);
        try {
            $db2 = Db::connect($cfg);           // second connection: both stock views are read at once
            try {
                $enquiry = new StockEnquiry(Catalog::load($db), new StockReader($db, $db2));
                return $enquiry->answer($text);
            } finally {
                $db2->close();
            }
        } finally {
            $db->close();
        }
    } catch (Throwable $e) {
        log_enquiry_error($e, $text);
        return Formatter::UNAVAILABLE;
    }
}

function log_enquiry_error(Throwable $e, string $text): void
{
    if (!is_dir(dirname(ERROR_LOG_FILE))) {
        @mkdir(dirname(ERROR_LOG_FILE), 0700, true);
    }
    $line = date('Y-m-d H:i:s') . ' ' . get_class($e) . ': ' . $e->getMessage()
        . ' | input: ' . substr(str_replace(["\r", "\n"], ' ', $text), 0, 200) . PHP_EOL;
    @file_put_contents(ERROR_LOG_FILE, $line, FILE_APPEND);
}
