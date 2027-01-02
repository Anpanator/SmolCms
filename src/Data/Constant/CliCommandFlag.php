<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

enum CliCommandFlag: string
{
    case GENERATE_MIGRATION = 'generate-migration';
    case GENERATE_AUDIT_ACTION_LABELS = 'generate-audit-action-labels';
    case GENERATE_JS_INTEGRITY = 'generate-js-integrity';
    case VERSION_ASSETS = 'version-assets';
    case VALIDATE_APPLICATION = 'validate-application';
    case GENERATE_VALIDATION_CONTRACT = 'generate-validation-contract';
    case GENERATE_OPENAPI = 'generate-openapi';
    case MIGRATIONS = 'migrations';
    case BACKUP = 'backup';
    case RESTORE = 'restore';
    case DELETE_PROJECTS = 'delete-projects';
    case WORKER = 'worker';
    case NOCONFIRM = 'noconfirm';
    case INIT_DB = 'init-db';
    case RESET = 'reset';
    case NO_IMPORT_TAGS = 'no-import-tags';
    case PROCESS_IMAGES = 'process-images';
    case CLEANUP_IMAGE_VARIANTS = 'cleanup-image-variants';
    case CLEANUP_AUDIT_LOG = 'cleanup-audit-log';
}
