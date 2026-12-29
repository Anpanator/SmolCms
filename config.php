<?php
declare(strict_types=1);

use SmolCms\Config\ConfigLoader;

require_once __DIR__ . '/src/Config/ConfigLoader.php';

// Persisted and API date-times are written as this zone's wall-clock values.
// Pin UTC so the web process, CLI workers, and tests agree regardless of the
// host PHP configuration; a deployment may override APP_TIMEZONE locally.
ConfigLoader::defineIfUndefined('APP_TIMEZONE', 'UTC');
date_default_timezone_set(APP_TIMEZONE);

// Defaults are defined only when config.local.php did not override them. The
// local file is optional, git-ignored, and loaded by ConfigLoader before this
// file. See docs/project-constants.adoc.
// Used in early application bootstrapping as input for open_basedir
// Note that some includes and other file access may already have happened at that point
ConfigLoader::defineIfUndefined('FS_DIRECTORY_WHITELIST', [
    ROOT_DIR . '/private',
    ROOT_DIR . '/src',
    ROOT_DIR . '/public/js',
    ROOT_DIR . '/public/css',
    ROOT_DIR . '/public/img',
    ROOT_DIR . '/public/openapi',
    // PHP's system upload temp directory is only needed when upload_tmp_dir is unset or
    // unusable (local development without docker). Docker pins upload_tmp_dir to
    // private/upload/tmp, which is already covered by the private directory above.
    ...PHP_TEMP_DIR_WHITELIST_ENTRIES,
]);

// In case app-level access checks should be more restrictive, you can be more specific here.
// Note this only affects access made through internal services. PHP-native file operations can only be influenced via
// FS_DIRECTORY_WHITELIST above. Also note that this config cannot be more permissive than FS_DIRECTORY_WHITELIST.
// You may define individual files OR directories here.
ConfigLoader::defineIfUndefined('FS_APP_LEVEL_WHITELIST', [
    ROOT_DIR . '/private/init',
    ROOT_DIR . '/private/sql',
    ROOT_DIR . '/private/upload',
    ROOT_DIR . '/private/img',
    // AssetService reads the shell, --generate-js-integrity updates its script
    // integrity attributes, and --version-assets rewrites the shell and public
    // JavaScript/CSS copies in the image build.
    ROOT_DIR . '/private/assets',
    ROOT_DIR . '/public/js',
    ROOT_DIR . '/public/css',
    ROOT_DIR . '/public/img',
    ROOT_DIR . '/public/openapi',
    // Upload handlers read PHP's temporary file through FileSystemAccessService. The
    // fallback system temp directory is only present when upload_tmp_dir is unusable.
    ...PHP_TEMP_DIR_WHITELIST_ENTRIES,
]);

// Privileged CLI operations (database backup/restore and the image worker lock)
// need roots the web process must never reach, most importantly private/db. Add
// external backup media or a relocated lock file here in config.local.php; every
// root must also be covered by FS_DIRECTORY_WHITELIST so PHP's open_basedir
// stays effective.
ConfigLoader::defineIfUndefined('FS_CLI_LEVEL_WHITELIST', [
    ROOT_DIR . '/private/db',
    ROOT_DIR . '/private/img',
]);

// Session cookie Secure flag. true forces it, false disables it, and null derives it from
// the request scheme. X-Forwarded-Proto is only honoured when REMOTE_ADDR is trusted.
ConfigLoader::defineIfUndefined('SESSION_COOKIE_SECURE', null);

ConfigLoader::defineIfUndefined('MIGRATION_DIR', ROOT_DIR . '/private/sql');

// Accept only these Host header values. Entries are hostnames or IP
// addresses, optionally with a port (`example.com:8443`); an entry without a
// port matches any port, and IPv6 literals are bracketed (`[::1]`). The
// loopback default keeps local/plain-HTTP development working; a deployment
// must add its public hostnames in config.local.php. The list must not be
// empty: an empty or invalid list aborts startup instead of accepting
// arbitrary Host headers.
ConfigLoader::defineIfUndefined('ALLOWED_HOSTS', ['localhost', '127.0.0.1', '[::1]']);

// Exact trusted origins (scheme://host[:port]) for same-origin fallback checks
// and for CORS response headers. Entries are compared against Origin/Referer,
// never the client-supplied Host header, and control Access-Control-Allow-Origin
// on CORS-enabled handlers; untrusted origins get no CORS allow headers. Scheme
// and host are case-insensitive, default ports are normalized, and a trailing
// slash is accepted. Wildcards and paths are not supported. Modern browsers send
// Sec-Fetch-Site and do not need this list for same-origin checks; leave it empty
// when every unsafe request carries the session CSRF token and no cross-origin
// browser client is allowed.
ConfigLoader::defineIfUndefined('ALLOWED_ORIGINS', []);

// Reverse proxies whose X-Forwarded-For and X-Forwarded-Proto headers may be
// trusted. Entries are IPv4/IPv6 addresses or CIDR ranges, and may be
// comma-separated. Empty trusts no peer, so both forwarded headers are ignored
// and REMOTE_ADDR / the actual connection scheme remain authoritative. The
// forwarded client address and scheme use the right-most header value, which
// the nearest trusted proxy appends. Set this to the deployment's proxy
// addresses in config.local.php, not here.
ConfigLoader::defineIfUndefined('TRUSTED_PROXIES', []);

// Default number of calendar months audit log entries are retained. The audit
// log cleanup task reads the runtime override from GlobalSettingsService; this
// constant is the fallback when no database override exists.
ConfigLoader::defineIfUndefined('AUDIT_LOG_RETENTION_MONTHS', 3);

// Database-backed abuse limits. Windows and cooldowns are in seconds. Login
// failures block after LOGIN_MAX_FAILURES and double the cooldown per further
// failure up to the cap. Register/upload/API-key limits count requests. These
// constants are fallback defaults; moderators can override them at runtime in
// Internal > Global Settings.
ConfigLoader::defineIfUndefined('RATE_LIMIT_WINDOW_SECONDS', 60);
ConfigLoader::defineIfUndefined('RATE_LIMIT_LOGIN_MAX_FAILURES', 5);
ConfigLoader::defineIfUndefined('RATE_LIMIT_LOGIN_COOLDOWN_SECONDS', 60);
ConfigLoader::defineIfUndefined('RATE_LIMIT_LOGIN_COOLDOWN_CAP_SECONDS', 3600);
ConfigLoader::defineIfUndefined('RATE_LIMIT_REGISTER_WINDOW_SECONDS', 3600);
ConfigLoader::defineIfUndefined('RATE_LIMIT_REGISTER_MAX_ATTEMPTS', 5);
ConfigLoader::defineIfUndefined('RATE_LIMIT_REGISTER_COOLDOWN_SECONDS', 900);
ConfigLoader::defineIfUndefined('RATE_LIMIT_UPLOAD_MAX_ATTEMPTS', 20);
ConfigLoader::defineIfUndefined('RATE_LIMIT_UPLOAD_COOLDOWN_SECONDS', 60);
ConfigLoader::defineIfUndefined('RATE_LIMIT_API_KEY_MAX_ATTEMPTS', 5);
ConfigLoader::defineIfUndefined('RATE_LIMIT_API_KEY_COOLDOWN_SECONDS', 60);

ConfigLoader::defineIfUndefined('IMAGE_STORAGE_DIR', ROOT_DIR . '/private/upload/img');
ConfigLoader::defineIfUndefined('IMAGE_THUMB_DIR', ROOT_DIR . '/public/img/thumb');
ConfigLoader::defineIfUndefined('IMAGE_SAMPLE_DIR', ROOT_DIR . '/private/img/sample');
ConfigLoader::defineIfUndefined('IMAGE_DOWNLOAD_DIR', ROOT_DIR . '/private/img/dl');
ConfigLoader::defineIfUndefined('IMAGE_PROCESSING_LOCK_FILE', ROOT_DIR . '/private/img/processing.lock');

// Maximum size of a JSON request body in bytes. JSON endpoints only carry
// small documents; the body is rejected with 413 before it is decoded.
// Multipart uploads use IMAGE_UPLOAD_MAX_TOTAL_BYTES and are not affected.
ConfigLoader::defineIfUndefined('JSON_REQUEST_MAX_BYTES', 64 * 1024);

// Per-request upload budget across all files. PHP's post_max_size and the web
// server's client_max_body_size must be at least this large; see docs/image-uploads.adoc.
ConfigLoader::defineIfUndefined('IMAGE_UPLOAD_MAX_TOTAL_BYTES', 100 * 1024 * 1024);

ConfigLoader::defineIfUndefined('INFO_LOG_FILE_PATH', ROOT_DIR . '/private/logs/info.log');
ConfigLoader::defineIfUndefined('ERROR_LOG_FILE_PATH', ROOT_DIR . '/private/logs/error.log');

// Explicit application debug flag. Defaults to false so stack traces are never
// exposed through PHP's display_errors setting.
ConfigLoader::defineIfUndefined('APP_DEBUG', false);
