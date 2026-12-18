<?php
// Copy to config/db.php and fill in. config/db.php is not committed.
// Use the read-only account (SELECT on stockreport, balanceorderreport and itemmaster only).
return array(
    'host' => '192.168.1.111',
    'user' => 'wa_stock_ro',
    'pass' => '',
    'name' => 'tally_io_demo_test',
);
