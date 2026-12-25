<?php

namespace Typefoundry\Letterpress\Preview;

/**
 * An e-mail that is not rendered, in the frame of the preview: the exception as a page of its own.
 *
 * @internal
 */
final class ErrorPage
{
    public static function html(\Throwable $exception): string
    {
        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
            .'body { margin: 0; padding: 24px; font: 14px/1.5 -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #991b1b; background: #fef2f2; } pre { overflow: auto; font-size: 12px; }'
            .'</style></head><body><b>'.self::e($exception::class).'</b>: '.self::e($exception->getMessage())
            .'<pre>'.self::e($exception->getTraceAsString()).'</pre></body></html>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
