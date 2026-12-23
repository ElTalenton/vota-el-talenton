<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

final class PublicMediaUrl
{
    public static function resolve(?string $path): ?string
    {
        $path = trim((string) $path);

        if ($path === ''
            || str_starts_with($path, '/')
            || str_contains($path, '://')
            || str_contains($path, '\\')
            || str_contains($path, "\0")
            || preg_match('#(^|/)\.\.(/|$)#', $path) === 1
            || ! Storage::disk('public')->exists($path)
        ) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
