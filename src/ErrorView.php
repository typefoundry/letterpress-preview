<?php

namespace Typefoundry\Letterpress\Preview;

use Typefoundry\Letterpress\Component\UnknownComponentException;
use Typefoundry\Letterpress\Highlight\CodeHighlighter;

/**
 * An exception of a render, for the preview: the message, the line of the template with the code around it, what
 * may fix it, the stack trace with the frames of the compiled templates shown as the lines of their templates.
 *
 * What is of a template engine is given by its package: the place in the template, the frames of its compiled ones.
 */
final class ErrorView
{
    /** Lines of the template shown before and after the line of the error */
    private const CONTEXT_LINES = 4;

    /**
     * @param \Throwable                                                                                                   $exception         as it was thrown
     * @param \Throwable                                                                                                   $main              the one of the chain that says what is wrong
     * @param array{name: string, path: ?string, code: string, line: int}|null                                             $place             the line of the template
     * @param list<string>                                                                                                 $hints             what may fix it
     * @param callable(array<string, mixed> $call, ?string $file, ?int $line): ?array{template: ?string, function: string} $templateFrame     a frame of a compiled template: its place in the template and what it is there; null: not one
     * @param string|null                                                                                                  $projectDirectory  the paths are shown from it
     * @param object|null                                                                                                  $fileLinkFormatter format($file, $line) gives the link to the IDE
     *
     * @return array{
     *     messageHtml: string, groups: list<array{folded: bool, frames: list<array<string, mixed>>}>, vendorFrames: int,
     *     class: string, shortClass: string, message: string, hints: list<string>, suggestions: list<string>,
     *     source: ?array{name: string, path: ?string, line: int, link: ?string, lines: list<array{number: int, html: string, error: bool}>},
     *     frames: list<array{function: string, file: ?string, line: ?int, link: ?string, kind: string, template: ?string}>,
     *     previous: list<array{class: string, message: string}>,
     *     text: string,
     * }
     */
    public static function create(\Throwable $exception, \Throwable $main, string $message, string $language, ?array $place, array $hints, callable $templateFrame, ?string $projectDirectory = null, ?object $fileLinkFormatter = null): array
    {
        $suggestions = [];
        $previous = [];
        for ($current = $exception; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof UnknownComponentException) {
                $suggestions = $current->suggestions;
            }
            if ($current !== $main && !str_contains($current->getMessage(), $main->getMessage())) {
                $previous[] = ['class' => $current::class, 'message' => $current->getMessage()];
            }
        }
        if ([] !== $suggestions) {
            // The suggestions are shown on their own
            $message = (string) preg_replace('/ Did you mean .*$/', '', $message);
        }

        $link = static function (?string $file, ?int $line) use ($fileLinkFormatter): ?string {
            if (null === $file || null === $fileLinkFormatter || !method_exists($fileLinkFormatter, 'format')) {
                return null;
            }
            $link = $fileLinkFormatter->format($file, $line ?? 1);

            return \is_string($link) && '' !== $link ? $link : null;
        };
        $relative = static fn (string $path): string => null !== $projectDirectory && str_starts_with($path, rtrim($projectDirectory, '/').'/')
            ? substr($path, \strlen(rtrim($projectDirectory, '/')) + 1)
            : $path;

        $source = null !== $place ? [
            'name' => $place['name'],
            'path' => null !== $place['path'] ? $relative($place['path']) : null,
            'line' => $place['line'],
            'link' => $link($place['path'], $place['line']),
            'lines' => self::excerpt($place['code'], $place['line'], $language),
        ] : null;

        // Each place of the trace is in the function of the next frame: the throw is in the first one
        $trace = $main->getTrace();
        $places = [['file' => $main->getFile(), 'line' => $main->getLine()], ...$trace];
        $frames = [];
        foreach ($places as $index => $place) {
            if (!isset($place['file']) && $index > 0) {
                continue;
            }
            $file = $place['file'] ?? null;
            $line = $place['line'] ?? null;
            $function = isset($trace[$index]) ? ($trace[$index]['class'] ?? '').($trace[$index]['type'] ?? '').$trace[$index]['function'].'()' : '{main}';
            // A place in a compiled template: what it is in the template
            ['template' => $template, 'function' => $label] = $templateFrame($trace[$index] ?? [], $file, $line) ?? ['template' => null, 'function' => null];

            $frames[] = [
                'function' => $label ?? $function,
                'file' => null !== $file ? $relative($file) : null,
                'line' => $line,
                'link' => $link($file, $line),
                'kind' => match (true) {
                    null !== $template => 'template',
                    null === $file => 'internal',
                    str_contains($file, '/vendor/') => 'vendor',
                    default => 'app',
                },
                'template' => $template,
            ];
        }

        // The frames of the vendors and of PHP together, folded: the ones of the application and the templates stand out
        $groups = [];
        foreach ($frames as $frame) {
            $folded = \in_array($frame['kind'], ['vendor', 'internal'], true);
            if ([] !== $groups && $groups[\count($groups) - 1]['folded'] === $folded) {
                $groups[\count($groups) - 1]['frames'][] = $frame;
            } else {
                $groups[] = ['folded' => $folded, 'frames' => [$frame]];
            }
        }

        return [
            'messageHtml' => self::messageHtml($message),
            'groups' => $groups,
            'vendorFrames' => \count(array_filter($frames, static fn (array $frame): bool => \in_array($frame['kind'], ['vendor', 'internal'], true))),
            'class' => $main::class,
            'shortClass' => substr((string) strrchr('\\'.$main::class, '\\'), 1),
            'message' => $message,
            'hints' => $hints,
            'suggestions' => $suggestions,
            'source' => $source,
            'frames' => $frames,
            'previous' => $previous,
            'text' => \sprintf("%s: %s\n%s\n\n%s", $main::class, $message, null !== $source ? \sprintf('in %s at line %d', $source['name'], $source['line']) : '', $exception->getTraceAsString()),
        ];
    }

    /**
     * The message as HTML: "quoted" parts and <twig:Name> as code.
     */
    public static function messageHtml(string $message): string
    {
        $html = htmlspecialchars($message, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        return (string) preg_replace(['/&quot;(.+?)&quot;/', '/(&lt;[A-Z][\w:]*(?: [^&]*)?&gt;)/'], ['<code>$1</code>', '<code>$1</code>'], $html);
    }

    /**
     * @return list<array{number: int, html: string, error: bool}>
     */
    private static function excerpt(string $code, int $line, string $language): array
    {
        $lines = preg_split('/\R/', $code) ?: [];
        $from = max(1, $line - self::CONTEXT_LINES);
        $to = min(\count($lines), $line + self::CONTEXT_LINES);

        $excerpt = [];
        for ($number = $from; $number <= $to; ++$number) {
            $excerpt[] = [
                'number' => $number,
                'html' => CodeHighlighter::highlight($lines[$number - 1], $language),
                'error' => $number === $line,
            ];
        }

        return $excerpt;
    }
}
