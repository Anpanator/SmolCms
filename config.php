<?php
declare(strict_types=1);
// Used in early application bootstrapping as input for open_basedir
// Note that some includes and other file access may already have happened at that point
const FS_DIRECTORY_WHITELIST = [
    ROOT_DIR . '/private',
    ROOT_DIR . '/src',
    ROOT_DIR . '/public/js',
    ROOT_DIR . '/public/img',
    // PHP's system upload temp directory is only needed when upload_tmp_dir is unset or
    // unusable (local development without docker). Docker pins upload_tmp_dir to
    // private/upload/tmp, which is already covered by the private directory above.
    ...PHP_TEMP_DIR_WHITELIST_ENTRIES,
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
