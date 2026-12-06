<?php

return [
    'enabled' => env('ACCOUNTING_BACKUPS_ENABLED', true),
    'mailer' => env('ACCOUNTING_BACKUP_MAILER', 'smtp'),
    'max_attachment_bytes' => 18 * 1024 * 1024,
];
