<?php
declare(strict_types=1);

/**
 * Reads registered numbers from a CSV (as saved by Excel). Checks only: nothing is saved here.
 *
 * Columns are found by their heading (any order, case ignored):
 *   mobile  - mobile / phone / number / whatsapp / contact   (required; several columns such as mobile1,
 *             mobile2, mobile3 are all read, and each valid number is registered under the row's name)
 *   name    - name / party / dealer / customer               (required)
 *   type    - type / kind / category / role: dealer or employee (staff, emp also = employee);
 *             may be left out when a type for the whole file is given
 *   note    - note / remark / city / comment                 (optional)
 * Without a heading row the columns are taken as: mobile, name, type, note.
 */
final class SenderImport
{
    private const HEADINGS = [
        'phone' => ['mobile', 'mobileno', 'mobilenumber', 'phone', 'phoneno', 'phonenumber', 'number', 'whatsapp', 'whatsappno', 'whatsappnumber', 'contact', 'contactno', 'mob', 'mobno', 'cell'],
        'name' => ['name', 'party', 'partyname', 'dealer', 'dealername', 'customer', 'customername', 'employee', 'employeename', 'fullname'],
        'kind' => ['type', 'kind', 'category', 'role', 'usertype'],
        'note' => ['note', 'notes', 'remark', 'remarks', 'city', 'comment', 'comments'],
    ];
    private const KINDS = ['dealer' => 'dealer', 'dealers' => 'dealer', 'employee' => 'employee', 'employees' => 'employee',
        'staff' => 'employee', 'emp' => 'employee'];

    /**
     * @return array{rows: array<int, array{line:int, phone:string, name:string, kind:string, note:?string}>,
     *               problems: array<int, array{line:int, text:string, reason:string}>}
     */
    public static function parse(string $csv, ?string $defaultKind = null): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);                 // Excel's UTF-8 marker
        $lines = preg_split('/\r\n|\r|\n/', $csv);
        $delim = substr_count($lines[0] ?? '', ';') > substr_count($lines[0] ?? '', ',') ? ';' : ',';
        $rows = $problems = [];
        $seen = [];
        $cols = null;
        foreach ($lines as $i => $raw) {
            $lineNo = $i + 1;
            if (trim($raw, " \t$delim") === '') {
                continue;
            }
            $cells = array_map(fn($c) => trim((string) $c), str_getcsv($raw, $delim, '"', ''));
            if ($cols === null) {
                $cols = self::headings($cells);
                if ($cols !== null) {
                    if (!isset($cols['phone'], $cols['name'])) {
                        $problems[] = ['line' => $lineNo, 'text' => $raw, 'reason' => 'heading row needs a mobile column and a name column'];
                        return ['rows' => [], 'problems' => $problems];
                    }
                    continue;                                              // heading row
                }
                $cols = ['phone' => 0, 'phones' => [0], 'name' => 1, 'kind' => 2, 'note' => 3];
            }
            $get = fn(string $k) => isset($cols[$k]) ? self::clean($cells[$cols[$k]] ?? '') : '';
            $name = preg_replace('/\s+/', ' ', $get('name'));
            $kindText = strtolower($get('kind'));
            $note = $get('note');
            // Each filled mobile cell is checked on its own; an empty row is reported once.
            $phoneCells = array_values(array_filter(array_map(fn($i) => self::clean($cells[$i] ?? ''), $cols['phones']), fn($c) => $c !== ''));
            foreach ($phoneCells ?: [''] as $rawPhone) {

            $reason = null;
            $phone = '';
            if (preg_match('/\d[.,]\d*E\+?\d+/i', $rawPhone)) {
                $reason = 'Excel turned the number into "' . $rawPhone . '"; format the mobile column as Text and save again';
            } elseif (preg_match('/\d{10}.*[,\/;&].*\d{10}/', $rawPhone)) {
                $reason = 'more than one number in the cell; put each number on its own row';
            } elseif (($phone = normalize_phone($rawPhone)) === '') {
                $reason = $rawPhone === '' ? 'no mobile number' : 'not a valid mobile number: "' . $rawPhone . '"';
            } elseif (str_starts_with($phone, '91') && strlen($phone) === 12 && !preg_match('/^91[6-9]/', $phone)) {
                $reason = 'not an Indian mobile number (should start with 6-9): "' . $rawPhone . '"';
            } elseif ($name === '') {
                $reason = 'no name';
            }
            $kind = $kindText !== '' ? (self::KINDS[$kindText] ?? null) : $defaultKind;
            if ($reason === null && $kind === null) {
                $reason = $kindText === '' ? 'no type (dealer or employee)' : 'type must be dealer or employee, not "' . $get('kind') . '"';
            }
            if ($reason === null && isset($seen[$phone])) {
                if ($seen[$phone] === $lineNo) {
                    continue;                                       // same number twice in one row
                }
                $reason = 'same number as line ' . $seen[$phone];
            }
            if ($reason !== null) {
                $problems[] = ['line' => $lineNo, 'text' => $raw, 'reason' => $reason];
                continue;
            }
            $seen[$phone] = $lineNo;
            $rows[] = ['line' => $lineNo, 'phone' => $phone, 'name' => $name, 'kind' => $kind, 'note' => $note !== '' ? $note : null];
            }
        }
        return ['rows' => $rows, 'problems' => $problems];
    }

    /** Cell text without spaces around it; NULL / N/A / - (as exported from a database or Excel) count as empty. */
    private static function clean(string $c): string
    {
        $c = trim($c);
        return in_array(strtoupper($c), ['NULL', 'N/A', 'NA', '-', '0'], true) ? '' : $c;
    }

    /** Short reason group, for counting skipped rows. */
    public static function reasonGroup(string $reason): string
    {
        return preg_replace(['/\s*"[^"]*"/', '/ line \d+$/', '/;.*$/'], ['', ' an earlier line', ''], $reason);
    }

    /** Column positions when the row is a heading row; null when it is data. */
    private static function headings(array $cells): ?array
    {
        $cols = [];
        foreach ($cells as $i => $c) {
            $key = preg_replace('/[^a-z]/', '', strtolower($c));
            foreach (self::HEADINGS as $field => $names) {
                if ($field === 'phone' && in_array($key, $names, true)) {
                    $cols['phones'][] = $i;               // every mobile column (mobile1, mobile2, ...)
                    $cols['phone'] ??= $i;
                    break;
                }
                if (!isset($cols[$field]) && in_array($key, $names, true)) {
                    $cols[$field] = $i;
                    break;
                }
            }
        }
        // A heading row has no phone-like cell and names at least two known columns.
        $hasDigits = (bool) array_filter($cells, fn($c) => preg_match('/\d{6,}/', preg_replace('/\D/', '', $c)));
        return !$hasDigits && count($cols) >= 2 ? $cols : null;
    }
}
