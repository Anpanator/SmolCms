<?php
declare(strict_types=1);

if (!defined('ROOT_DIR')) {
    define('ROOT_DIR', __DIR__);
}

// Runtime value (function call), therefore defined via define() instead of a const expression.
if (!defined('PHP_TEMP_DIR')) {
    define('PHP_TEMP_DIR', sys_get_temp_dir());
}

// PHP only needs the system temp directory in open_basedir when upload_tmp_dir is unset or
// unusable. Docker pins upload_tmp_dir to private/upload/tmp, which is already whitelisted
// through the project's private directory.
if (!defined('PHP_TEMP_DIR_WHITELIST_ENTRIES')) {
    $uploadTmpDir = ini_get('upload_tmp_dir');
    $uploadTmpDirUsable = is_string($uploadTmpDir)
        && $uploadTmpDir !== ''
        && is_dir($uploadTmpDir)
        && is_writable($uploadTmpDir);
    define('PHP_TEMP_DIR_WHITELIST_ENTRIES', $uploadTmpDirUsable ? [] : [PHP_TEMP_DIR]);
}

if (!defined('DATABASE_FILE')) {
    define('DATABASE_FILE', ROOT_DIR . '/private/db/smolcms.sq3');
}
if (!defined('MIGRATION_BASELINE_FILE')) {
    define('MIGRATION_BASELINE_FILE', ROOT_DIR . '/private/init/migration_baseline.txt');
}
