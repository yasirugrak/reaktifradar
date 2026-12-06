<?php

namespace App\Accounting\Backups;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class Files
{
    public static function prune(): void
    {
        $directory = storage_path('app/private/accounting-backups');
        foreach (glob($directory.'/*') ?: [] as $path) {
            if (is_link($path) || filemtime($path) >= time() - 172800) {
                continue;
            }
            if (is_dir($path)) {
                File::deleteDirectory($path);
            } elseif (str_ends_with($path, '.xlsx')) {
                unlink($path);
            }
        }
    }

    public static function path(): string
    {
        $directory = storage_path('app/private/accounting-backups');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory.'/'.Str::uuid().'.xlsx';
        touch($path);
        chmod($path, 0600);

        return $path;
    }
}
