<?php
declare(strict_types=1);

const ROOT_DIR = __DIR__;

// Runtime value (function call), therefore defined via define() instead of a const expression.
define('PHP_TEMP_DIR', sys_get_temp_dir());

// PHP only needs the system temp directory in open_basedir when upload_tmp_dir is unset or
// unusable. Docker pins upload_tmp_dir to private/upload/tmp, which is already whitelisted
// through the project's private directory.
$uploadTmpDir = ini_get('upload_tmp_dir');
$uploadTmpDirUsable = is_string($uploadTmpDir)
    && $uploadTmpDir !== ''
    && is_dir($uploadTmpDir)
    && is_writable($uploadTmpDir);
define('PHP_TEMP_DIR_WHITELIST_ENTRIES', $uploadTmpDirUsable ? [] : [PHP_TEMP_DIR]);

const DATABASE_FILE = ROOT_DIR . '/private/db/smolcms.sq3';
const MIGRATION_BASELINE_FILE = ROOT_DIR . '/private/init/migration_baseline.txt';
