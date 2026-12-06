<?php

declare(strict_types=1);

namespace SmolCms\Data\Constant;

enum CliCommandFlag: string
{
    case GENERATE_MIGRATION = 'generate-migration';
    case GENERATE_JS_INTEGRITY = 'generate-js-integrity';
    case GENERATE_VALIDATION_CONTRACT = 'generate-validation-contract';
    case GENERATE_OPENAPI = 'generate-openapi';
    case MIGRATIONS = 'migrations';
    case BASELINE_MIGRATIONS = 'baseline-migrations';
    case BACKUP = 'backup';
    case RESTORE = 'restore';
    case WORKER = 'worker';
    case NOCONFIRM = 'noconfirm';
    case INIT_DB = 'init-db';
    case RESET = 'reset';
    case PROCESS_IMAGES = 'process-images';
}
