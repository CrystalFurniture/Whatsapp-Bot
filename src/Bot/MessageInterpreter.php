<?php
declare(strict_types=1);

/**
 * Works out what a WhatsApp message asks for, with fixed word lists (no AI):
 *   greeting | help | ignore (thanks/ok/emoji) | models (the model numbers found in it).
 *
 * Model names are protected: a comma-separated part is first tried exactly as typed; only if that is not a
 * model are filler words (hai, kya, stock, please, ...) removed, and then only from the start and end of
 * the part, so a name such as "Allen Bed Drawer - Set Of 2" is never cut.
 */
final class MessageInterpreter
{
    private const GREETING = [
        'hi', 'hii', 'hiii', 'hiiii', 'hello', 'helo', 'hellow', 'hlo', 'hey', 'heyy', 'namaste', 'namaskar', 'namskar',
        'namasker', 'good', 'morning', 'afternoon', 'evening', 'gm', 'gud', 'mrng', 'ram', 'jai', 'shree', 'shri',
        'krishna', 'radhe', 'sat', 'sri', 'akal', 'नमस्ते', 'नमस्कार', 'राम', 'जय', 'श्री', 'हाय', 'हॅलो', 'हेलो',
        'सुप्रभात', 'शुभ', 'प्रभात',
    ];
    private const HELP = ['help', 'hlp', 'menu', 'start', 'info', 'madad', 'मदद'];
    private const ACK = [
        'ok', 'okk', 'okay', 'okey', 'k', 'kk', 'thanks', 'thank', 'thanku', 'thankyou', 'thx', 'tq', 'ty', 'you',
        'dhanyavad', 'dhanyawad', 'shukriya', 'done', 'noted', 'fine', 'great', 'nice', 'accha', 'achha', 'theek',
        'thik', 'haan', 'ha', 'धन्यवाद', 'शुक्रिया', 'ठीक', 'अच्छा', 'हां', 'हाँ',
    ];
    private const FILLER = [
        // English
        'stock', 'stocks', 'available', 'availability', 'avail', 'avl', 'availble', 'check', 'checking', 'please',
        'pls', 'plz', 'kindly', 'qty', 'quantity', 'quantities', 'of', 'for', 'the', 'is', 'are', 'in', 'me', 'my',
        'model', 'models', 'modal', 'item', 'items', 'no', 'number', 'num', 'sir', 'madam', 'maam', 'sr', 'need',
        'want', 'required', 'require', 'how', 'many', 'much', 'what', 'whats', 'any', 'there', 'ready', 'send', 'tell',
        'give', 'status', 'current', 'today', 'now', 'about', 'details', 'update', 'can', 'i', 'we', 'u', 'pl',
        // Hindi (Latin script)
        'hai', 'he', 'h', 'hain', 'kya', 'kyaa', 'ka', 'ki', 'ke', 'ko', 'kitna', 'kitne', 'kitni', 'batao', 'bataye',
        'bataiye', 'bata', 'dikhao', 'chahiye', 'chaiye', 'mein', 'maal', 'mal', 'abhi', 'aaj', 'hoga', 'milega',
        'ho', 'to', 'toh', 'bhi', 'wala', 'wale', 'ji', 'bhai', 'sirji',
        // Marathi (Latin script)
        'aahe', 'ahe', 'aahet', 'ahet', 'kiti', 'sanga', 'saanga', 'sangaa', 'kay', 'mala', 'pahije', 'havay', 'ase',
        // Devanagari
        'स्टॉक', 'स्टोक', 'है', 'हैं', 'क्या', 'का', 'की', 'के', 'को', 'कितना', 'कितने', 'बताओ', 'बताइए', 'दिखाओ',
        'चाहिए', 'उपलब्ध', 'अभी', 'आहे', 'आहेत', 'किती', 'सांगा', 'काय', 'मला', 'पाहिजे', 'मॉडल', 'मॉडेल', 'माल',
        'प्लीज', 'कृपया', 'भाई', 'जी', 'सर',
    ];
    /** Words that join two models inside one part: "CS-156 aur MD-211". */
    private const JOINERS = '/\s+(?:and|aur|or|ani|va|और|आणि|व)\s+|\s*&\s*/iu';

    /** @var array<string, string> word => group */
    private array $words = [];

    public function __construct()
    {
        foreach (['filler' => self::FILLER, 'ack' => self::ACK, 'help' => self::HELP, 'greeting' => self::GREETING] as $group => $list) {
            foreach ($list as $w) {
                $this->words[mb_strtolower($w)] = $group;
            }
        }
    }

    /**
     * @param callable():Catalog $catalog called only when the message may contain model numbers
     * @return array{kind:string, models:string[]}
     */
    public function interpret(string $text, callable $catalog): array
    {
        $tokens = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $groups = [];
        $other = false;
        foreach ($tokens as $t) {
            $w = self::clean($t);
            if ($w === '') {
                continue;                                   // emoji / punctuation only
            }
            if (isset($this->words[$w])) {
                $groups[$this->words[$w]] = true;
            } else {
                $other = true;
            }
        }
        if (!$other) {
            if (isset($groups['help'])) {
                return ['kind' => 'help', 'models' => []];
            }
            if (isset($groups['greeting'])) {
                return ['kind' => 'greeting', 'models' => []];
            }
            if (isset($groups['filler'])) {
                return ['kind' => 'help', 'models' => []];   // e.g. "stock?" with no model
            }
            return ['kind' => 'ignore', 'models' => []];     // "ok", "thanks", 👍
        }

        $cat = $catalog();
        $models = [];
        foreach (StockEnquiry::parse($text) as $part) {
            if ($this->isModel($cat, $part)) {
                $models[] = $part;
                continue;
            }
            foreach (preg_split(self::JOINERS, $part, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sub) {
                $t = $this->trimFiller($sub);
                if ($t === '') {
                    continue;
                }
                if ($this->isModel($cat, $t)) {
                    $models[] = $t;
                    continue;
                }
                $each = preg_split('/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count($each) > 1 && !array_filter($each, fn($e) => !$this->isModel($cat, $e))) {
                    array_push($models, ...$each);         // "CS-156 MD-211" without a comma
                    continue;
                }
                $models[] = rtrim($t, '?!');                // shown as "... – Not found."
            }
        }
        return $models ? ['kind' => 'models', 'models' => $models] : ['kind' => 'help', 'models' => []];
    }

    /** Remove known words from the start and end of a part only. */
    private function trimFiller(string $s): string
    {
        $tokens = preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $isWord = fn(string $t) => ($w = self::clean($t)) === '' || isset($this->words[$w]);
        while ($tokens && $isWord($tokens[0])) {
            array_shift($tokens);
        }
        while ($tokens && $isWord($tokens[count($tokens) - 1])) {
            array_pop($tokens);
        }
        return trim(implode(' ', $tokens));
    }

    private function isModel(Catalog $cat, string $s): bool
    {
        // Model names are plain Latin text. Matching ignores other characters, so without this check a whole
        // Hindi/Marathi sentence around a model ("स्टॉक CS-156 है क्या") would count as the model itself.
        if (preg_match('/[^\x20-\x7E]/', $s)) {
            return false;
        }
        return $cat->resolve($s)['type'] === 'items';
    }

    private static function clean(string $token): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $token));
    }
}
