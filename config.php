<?php
declare(strict_types=1);
// Used in early application bootstrapping as input for open_basedir
// Note that some includes and other file access may already have happened at that point
const FS_DIRECTORY_WHITELIST = [
    ROOT_DIR . '/private',
    ROOT_DIR . '/src',
    ROOT_DIR . '/public/js',
    ROOT_DIR . '/public/img',
    // PHP's upload temp directory when upload_tmp_dir is not overridden (local development
    // without docker). In docker, php.ini pins upload_tmp_dir to private/upload/tmp instead.
    PHP_TEMP_DIR,
];

// In case app-level access checks should be more restrictive, you can be more specific here.
// Note this only affects access made through internal services. PHP-native file operations can only be influenced via
// FS_DIRECTORY_WHITELIST above. Also note that this config cannot be more permissive than FS_DIRECTORY_WHITELIST.
// You may define individual files OR directories here.
const FS_APP_LEVEL_WHITELIST = [
    ROOT_DIR . '/private/init',
    ROOT_DIR . '/private/sql',
    ROOT_DIR . '/private/upload',
    ROOT_DIR . '/private/img',
    // AssetService reads the shell and --generate-js-integrity updates its script integrity attributes.
    ROOT_DIR . '/private/assets',
    ROOT_DIR . '/public/js',
    ROOT_DIR . '/public/img',
];

// Session cookie Secure flag. true forces it, false disables it, and null derives it from
// the request scheme (HTTPS or a trusted X-Forwarded-Proto header).
const SESSION_COOKIE_SECURE = null;

// Accept only these Host header values when the array is non-empty. Entries are
// hostnames or IP addresses, optionally with a port (`example.com:8443`); an
// entry without a port matches any port. Leave empty to skip Host validation,
// for example when a trusted reverse proxy already rejects unknown hosts.
const ALLOWED_HOSTS = [];

// Database-backed abuse limits. Windows and cooldowns are in seconds. Login
// failures block after LOGIN_MAX_FAILURES and double the cooldown per further
// failure up to the cap. Register/upload/API-key limits count requests.
const RATE_LIMIT_WINDOW_SECONDS = 60;
const RATE_LIMIT_LOGIN_MAX_FAILURES = 5;
const RATE_LIMIT_LOGIN_COOLDOWN_SECONDS = 60;
const RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS = 3600;
const RATE_LIMIT_REGISTER_WINDOW_SECONDS = 3600;
const RATE_LIMIT_REGISTER_MAX_ATTEMPTS = 5;
const RATE_LIMIT_REGISTER_COOLDOWN_SECONDS = 900;
const RATE_LIMIT_UPLOAD_MAX_ATTEMPTS = 20;
const RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS = 60;
const RATE_LIMIT_API_KEY_MAX_ATTEMPTS = 5;
const RATE_LIMIT_API_KEY_COOLDOWN_SECONDS = 60;

const MIGRATION_DIR = ROOT_DIR . '/private/sql';

const IMAGE_STORAGE_DIR = ROOT_DIR . '/private/upload/img';
const IMAGE_THUMB_DIR = ROOT_DIR . '/public/img/thumb';
const IMAGE_SAMPLE_DIR = ROOT_DIR . '/private/img/sample';
const IMAGE_DOWNLOAD_DIR = ROOT_DIR . '/private/img/dl';
const IMAGE_PROCESSING_LOCK_FILE = ROOT_DIR . '/private/img/processing.lock';

// Per-request upload budget across all files. PHP's post_max_size and the web
// server's client_max_body_size must be at least this large; see docs/image-uploads.adoc.
const IMAGE_UPLOAD_MAX_TOTAL_BYTES = 100 * 1024 * 1024;

const INFO_LOG_FILE_PATH = ROOT_DIR . '/private/logs/info.log';
const ERROR_LOG_FILE_PATH = ROOT_DIR . '/private/logs/error.log';

// Explicit application debug flag. Defaults to false so stack traces are never
// exposed through PHP's display_errors setting.
const APP_DEBUG = false;
