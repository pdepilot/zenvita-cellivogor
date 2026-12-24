<?php

/**
 * Production configuration example (placeholders only).
 * Copy to config/database.php on the server and fill in real credentials.
 * Never commit real database passwords or Flutterwave secret keys to Git.
 */
return [
    'host' => '127.0.0.1',
    'name' => 'YOUR_PRODUCTION_DB_NAME',
    'user' => 'YOUR_PRODUCTION_DB_USER',
    'pass' => 'YOUR_PRODUCTION_DB_PASSWORD',
    // Prefer environment variables (FLW_*) or portal Settings -> Payment;
    // these keys act as config-file fallbacks when env and settings are unset.
    'flw_public_key' => '',
    'flw_secret_key' => '',
    'flw_secret_hash' => '',
    'flw_base_url' => 'https://api.flutterwave.com/v3',
    'flw_currency' => 'NGN',
];
