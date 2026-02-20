<?php
/**
 * KSeF 2.0 Application Configuration
 * Production-ready configuration for the Polish National e-Invoice System
 */

// Session configuration
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
ini_set('session.cookie_secure', 1);

// Application settings
define('APP_NAME', 'KSeF 2.0 Invoice Manager');
define('APP_VERSION', '2.0.0');
define('DEFAULT_TIMEZONE', 'Europe/Warsaw');

// Set default timezone
date_default_timezone_set(DEFAULT_TIMEZONE);

// KSeF 2.0 API URLs
define('KSEF_API_PROD_URL', 'https://ksef.mf.gov.pl/api');
define('KSEF_API_TEST_URL', 'https://ksef-test.mf.gov.pl/api');
define('KSEF_API_DEMO_URL', 'https://ksef-demo.mf.gov.pl/api');

// Default API environment - PRODUCTION
define('KSEF_API_DEFAULT_ENV', 'prod');

// KSeF 2.0 public key endpoints for certificate encryption
define('KSEF_PUBLIC_KEY_PROD', 'https://ksef.mf.gov.pl/api/online/Certificate/Pem');
define('KSEF_PUBLIC_KEY_TEST', 'https://ksef-test.mf.gov.pl/api/online/Certificate/Pem');
define('KSEF_PUBLIC_KEY_DEMO', 'https://ksef-demo.mf.gov.pl/api/online/Certificate/Pem');

// KSeF 2.0 session timeout (in seconds) - 2 hours
define('KSEF_SESSION_TIMEOUT', 7200);

// Certificate storage directory
define('CERT_DIR', __DIR__ . '/../certificates/');

// KSeF 2.0 XML namespace for FA(2) invoice schema
define('KSEF_FA2_NAMESPACE', 'http://crd.gov.pl/wzor/2023/06/29/12648/');

// User roles
define('ROLE_ADMIN', 'admin');
define('ROLE_MANAGER', 'manager');
define('ROLE_USER', 'user');

// Define pagination settings
define('ITEMS_PER_PAGE', 20);

// File paths
define('TEMPLATE_DIR', __DIR__ . '/../templates/');
define('EXPORT_DIR', __DIR__ . '/../exports/');
define('INVOICE_ARCHIVE_DIR', __DIR__ . '/../archives/');

// Ensure required directories exist
foreach ([EXPORT_DIR, INVOICE_ARCHIVE_DIR, CERT_DIR] as $dir) {
    if (!file_exists($dir)) {
        mkdir($dir, 0700, true);
    }
}

// Error reporting
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../logs/error.log');

// Create logs directory if it doesn't exist
if (!file_exists(__DIR__ . '/../logs')) {
    mkdir(__DIR__ . '/../logs', 0755, true);
}

// Include database configuration
require_once __DIR__ . '/database.php';

// Include utility functions
require_once __DIR__ . '/../includes/functions.php';

// Include class autoloader
require_once __DIR__ . '/../includes/autoloader.php';

// Autoload Composer packages if available
$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}
