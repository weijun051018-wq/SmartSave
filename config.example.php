<?php
// ---- App configuration ----
define('APP_NAME', 'SmartSave');
define('CURRENCY', 'RM');

// MySQL connection (XAMPP default: host 127.0.0.1, user root, no password).
// Create the database first by importing data/schema.sql via phpMyAdmin or the mysql CLI.
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'smartsave');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');

// Optional: set a Google Gemini API key to enable the "Ask the AI coach" chat on the Insights page.
// Get a free key at https://aistudio.google.com/apikey, then paste it between the quotes below
// (or set it as the GEMINI_API_KEY environment variable instead, which is safer for a shared server).
// Leave empty ('') to keep the chat disabled; the rest of the site (forecasts, alerts, etc.) still works.
// Read the .env file in the root directory and inject environment variables
$envFile = __DIR__ . '/.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $v = trim($v, "\"'");
        putenv("$k=$v");
        $_ENV[$k] = $v;
    }
}

// leave this blank (i.e., ''), the code will securely read the value from the .env file.
define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');   // paste your key here or set the env var
define('GEMINI_MODEL', 'gemini-3.5-flash-lite');

// Spending categories (Malaysia-flavoured). 'need' / 'want' drive the 50/30/20 analysis.
const CATEGORIES = [
    'Food & Drinks'   => 'want',
    'Groceries'       => 'need',
    'Transport'       => 'need',
    'Rent & Utilities'=> 'need',
    'Education'       => 'need',
    'Shopping'        => 'want',
    'Entertainment'   => 'want',
    'Subscriptions'   => 'want',
    'Health'          => 'need',
    'Other'           => 'want',
];
const INCOME_CATEGORIES = ['Allowance', 'Salary', 'Part-time', 'Freelance', 'Other income'];
const PAYMENT_METHODS = ['Cash', "Touch 'n Go eWallet", 'DuitNow QR', 'Debit Card', 'Credit Card', 'Online Banking'];

date_default_timezone_set('Asia/Kuala_Lumpur');
