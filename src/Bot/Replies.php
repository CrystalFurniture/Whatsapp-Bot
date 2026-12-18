<?php
declare(strict_types=1);

/** Fixed reply texts. Each can be changed in config/whatsapp.php under 'texts'. */
final class Replies
{
    private const DEFAULTS = [
        'greeting' => "*Welcome to Crystal Furnitech!* 👋\nCheck our latest furniture stock availability anytime.\n\nSelect an option below, or simply type a model number.",
        'help' => "Select an option below, or simply type a model number.\nExample: CS-156",
        'menu_footer' => 'Crystal Furnitech · Stock Assistant',
        'ask_model' => "Please type the model number.\nExample: *CS-156* or *CS-156 (ST-152)*",
        'ask_models' => "Please type up to 10 model numbers, separated by commas.\nExample: *CS-156, MD-211, CT-01*",
        'support' => "For help, please contact the Crystal Furnitech office:\n📞 +91 88058 80505",
        'non_text' => 'Please send model numbers as a text message, separated by commas.',
        'unregistered' => 'Sorry, this number is not registered for stock enquiries. Please contact Crystal Furnitech to get access.',
        'rate_limited' => 'You are sending messages too quickly. Please wait a minute and try again.',
    ];

    /** Reply buttons under the welcome / help message (WhatsApp allows 3, titles up to 20 characters). */
    public const MENU_BUTTONS = [
        ['id' => 'menu_check', 'title' => '🔍 Check Stock'],
        ['id' => 'menu_multi', 'title' => '📦 Multiple Models'],
        ['id' => 'menu_support', 'title' => '🎧 Contact Support'],
    ];

    /** Which reply each button gives. */
    public const BUTTON_REPLIES = [
        'menu_check' => 'ask_model',
        'menu_multi' => 'ask_models',
        'menu_support' => 'support',
    ];

    /** Replies sent as the button menu. */
    public const MENU_KINDS = ['greeting', 'help'];

    public function __construct(private array $overrides = [])
    {
    }

    public function get(string $kind): string
    {
        return $this->overrides[$kind] ?? self::DEFAULTS[$kind];
    }

    /** WhatsApp text messages are limited to 4,096 characters: split long replies at line breaks. */
    public static function split(string $text, int $max = 4000): array
    {
        if (mb_strlen($text) <= $max) {
            return [$text];
        }
        $parts = [];
        $cur = '';
        foreach (explode("\n", $text) as $line) {
            $candidate = $cur === '' ? $line : $cur . "\n" . $line;
            if (mb_strlen($candidate) > $max && $cur !== '') {
                $parts[] = rtrim($cur);
                $cur = $line;
            } else {
                $cur = $candidate;
            }
        }
        if (trim($cur) !== '') {
            $parts[] = rtrim($cur);
        }
        return $parts;
    }
}
