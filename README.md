# Stock enquiry prototype

Type model numbers, separated by commas, and get each model's **Net Available** stock. This is the same figure as the
"Net Available" column of the ERP's `ItemWiseStock.php` report.

The prototype reads the ERP's existing views and changes nothing in the ERP:

| Source | Used for |
|---|---|
| `itemmaster` (Finished Goods, not deleted) | the list of models, for matching what the user typed |
| `stockreport` | stock at Mahalgaon and the Factory |
| `balanceorderreport` | pending order quantity (PartyDue) |

Net Available = (Mahalgaon + Factory) − PartyDue. If it is 0 or below, the reply says "0 – Out of stock".
Quantities are rounded to whole numbers, the same way the report displays them.

## Run

Needs PHP 8.2 or newer. `.\bot.bat` and the start/run scripts find it through `services\php.bat`: first the path in
`config\php_path.txt` (optional, one line with the full path of php.exe), then `C:\php83`, `C:\php82`, `C:\php`,
`C:\xampp\php`, then php.exe on the PATH. Run every PHP command through `.\bot.bat` (as below).

```
.\bot.bat enquiry.php "CS-156 (ST-152), MD-211, FN2243926"
start_local.bat        → http://127.0.0.1:8095 (only this computer can open it)
```

## How typed models are matched (in this order)

1. **Exact name.** Letter case and spaces don't matter: `cs-156 (st-152)`. If the item master has the same product
   entered twice with different punctuation (`CT-01` / `CT01`), both are listed.
2. **Same letters and digits.** Hyphens, brackets and other punctuation are ignored: `CS156 ST152`.
3. **Alias.** The item master's `itemAlias` field: `FN2243926`.
4. **Model family.** `CS-156` lists every CS-156 variant, up to 20, but not `CS-1560`.
5. **Not found.** Up to 3 "Did you mean" suggestions, for names at most 2 letters or digits different.

## Database access

- Read-only account `wa_stock_ro`. It can SELECT the 3 objects above, only from this PC (192.168.1.118), and nothing else.
- Settings are in `config/db.php`. This file is not committed; `config/db.sample.php` is the template.
- Every session is also set to read-only, with a 20-second limit per query.
- The item names are sent as escaped SQL values rather than through server-side prepared statements. On this server,
  prepared statements on these views fail with error 1615, because `table_definition_cache` is set to 400 and the
  server has about 3,000 tables. Server settings were left unchanged.
- If the database can't be reached, the reply is "Stock information is temporarily unavailable". It never shows 0.
  The error is written to `logs/enquiry-error.log`.

## Tests

```
.\bot.bat tests\cases.php    offline: matching, quantity rules, reply layout, error handling
.\bot.bat tests\live.php     dev database: account permissions, writes refused, speed (10 models < 3 s)
.\bot.bat tests\parity.php   every model compared with ItemWiseStock.php's own calculation (takes about 30 s)
```

`parity.php` runs the report's own query code using the ERP's database settings, in a read-only session.

## WhatsApp

```
Meta ──HTTPS──► tunnel ──► start_webhook.bat (127.0.0.1:8096, serves web\webhook only)
                              │ checks the signature, stores each message once, answers Meta "200 OK" at once
                              ▼
                        data\bot.sqlite  (messages, replies, registered numbers; not the ERP database)
                              ▲
                        start_worker.bat ──► the stock lookup above ──► WhatsApp Cloud API (reply)
```

- **Settings:** `config/whatsapp.php`, not committed; `config/whatsapp.sample.php` is the template.
  `send_enabled => false` is a dry run: replies are only recorded. `bot_enabled => false` stops replies.
- **Who can ask:** only registered numbers get stock.
  ```
  .\bot.bat bin\senders.php add 9876543210 "Sharma Furniture" dealer
  .\bot.bat bin\senders.php list | disable <mobile> | enable <mobile>
  ```
  Any other number gets "not registered", at most once a day, and never sees stock.
- **What the bot replies to:**
  - **Model numbers:** comma-separated, or inside a sentence ("CS-156 hai kya?", "स्टॉक MD-211 है क्या",
    "SWDN-07 aur CSI-170 ka stock batao").
  - **Greetings and help:** "hi", "namaste", "help".
  - **No reply:** "ok", "thanks", emoji.
  - **Anything that isn't text:** asked to send text.
  - Only messages to the configured phone number are handled, and none older than 24 hours.
- **Limits and safety:**
  - More than 10 messages a minute (or 300 a day) from one number gets one "too quickly" message.
  - Failed sends are retried after 10 s, 30 s, 2 min and 10 min, then marked failed.
  - Delivery status (delivered/read/failed) is recorded.
  - A database failure gets "temporarily unavailable". It is never shown as 0.
- **Local testing without Meta:** start both .bat files, then
  ```
  .\bot.bat tools\simulate.php --verify
  .\bot.bat tools\simulate.php 9000000001 "CS-156 hai kya?"   (add the number first)
  ```
  `.\bot.bat tests\whatsapp.php` runs the offline tests.

The extensions the bot needs (mysqli, curl, openssl, mbstring, pdo_sqlite) that the PHP found does not load already
are loaded with `-d` options when the bot starts; no php.ini is changed.

## Running permanently (Windows scheduled tasks)

`services\install.ps1` (asks for administrator rights) registers three tasks under `WhatsAppBot\` that start at
boot as SYSTEM, before anyone logs in: **Webhook** (`services\run_webhook.bat`), **Tunnel** (`run_tunnel.bat`,
the fixed ngrok address in `config\ngrok-bot.yml`) and **Worker** (`run_worker.bat`). Each wrapper restarts its
program 5 seconds after it stops and writes `logs\webhook.log`, `logs\tunnel.log`, `logs\worker.log`
(rotated at 10 MB). The install also turns off sleep/hibernate on mains power.

- Status (no admin needed): `powershell -ExecutionPolicy Bypass -File services\status.ps1`
- New token / settings: just save `config\whatsapp.php` or `config\db.php`; the worker reloads within ~10 s.
- Stop and remove: `services\uninstall.ps1`.
- Do not also run the `start_*.bat` windows while the tasks are installed.
