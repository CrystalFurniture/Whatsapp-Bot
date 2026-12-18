<?php
// Copy to config/whatsapp.php and fill in. config/whatsapp.php is not committed (it holds secrets).
// Values come from the Meta app (developers.facebook.com > your app > WhatsApp > API Setup / App settings > Basic).
return [
    'app_secret'      => '',        // App settings > Basic > App Secret (used to check webhook signatures)
    'verify_token'    => '',        // any long random text; enter the same text in Meta's webhook settings
    'access_token'    => '',        // permanent System User token with whatsapp_business_messaging
    'phone_number_id' => '',        // WhatsApp > API Setup > Phone number ID (only this number is answered)
    'api_version'     => 'v21.0',

    'send_enabled'    => false,     // false = dry run (replies recorded, nothing sent). true = really send.
    'bot_enabled'     => true,      // false = messages stored but not answered (emergency switch)
    'ca_file'         => '',        // only if PHP cannot verify HTTPS certificates

    'rate_per_minute' => 10,        // messages per number per minute before "too quickly"
    'rate_per_day'    => 300,

    // Optional reply wording. Keys: greeting, help, non_text, unregistered, rate_limited
    'texts'           => [],
];
