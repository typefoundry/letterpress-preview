<?php

namespace Typefoundry\Letterpress\Preview;

use Typefoundry\Letterpress\Rendering\TagTrace;

/**
 * The code of a template for the page: highlighted, cut into lines, each component in a <span data-tag="its place">,
 * from its opening tag to the closing one. The places are the ones TagTrace writes into the e-mail.
 */
final class TemplateCode
{
    /** What has no tags of components inside, then a tag: its name, its attributes, its end */
    private const TOKEN = '\{\{--.*?--\}\}|\{\#.*?\#\}|\{%-?\s*verbatim\s*-?%\}.*?\{%-?\s*endverbatim\s*-?%\}|@verbatim\b.*?@endverbatim\b|\{\{.*?\}\}|\{%.*?%\}|\{!!.*?!!\}'
        .'|<(?<close>/?)(?<name>twig:[A-Za-z_][\w:.\-]*|[a-z][a-z0-9\-]*:[A-Z][\w:.\-]*|(?=[\w:]*[a-z]|A[\s/>])[A-Z][\w:]*)(?=[\s/>])'
        .'(?:\{\#.*?\#\}|\{\{.*?\}\}|"(?:\{\{.*?\}\}|[^"])*"|\'(?:\{\{.*?\}\}|[^\'])*\'|[^>"\'{/]|\{|/(?!>))*(?<end>/?)>';

    /** PHP inside a Blade template, to the end of the file when it is not closed. In Twig it is a text, an example of code */
    private const PHP = '@php\b(?!\s*\().*?@endphp\b|<\?(?:php\b|=).*?(?:\?>|\z)|';

    /**
     * The components of a template, the outer ones first.
     *
     * @param string $language twig, blade: PreviewEngine::language()
     *
     * @return list<array{name: string, place: string, start: int, end: int}> bytes of the code
     */
    public static function components(string $code, string $language): array
    {
        $components = $open = [];
        preg_match_all('~'.('blade' === $language ? self::PHP : '').self::TOKEN.'~s', $code, $tags, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        foreach ($tags as $tag) {
            $name = $tag['name'][0] ?? null;
            // A slot is a part of its component
            if (null === $name || 'Slot' === $name || str_ends_with($name, ':Slot') || str_ends_with($name, ':block')) {
                continue;
            }
            [$text, $start] = $tag[0];
            $end = $start + \strlen((string) $text);
            if ('/' !== $tag['close'][0]) {
                $components[] = ['name' => $name, 'place' => TagTrace::id($code, $start), 'start' => $start, 'end' => $end];
                if ('/' !== $tag['end'][0]) {
                    $open[] = \count($components) - 1;
                }
            } elseif ([] !== $open && $components[$open[\count($open) - 1]]['name'] === $name) {
                $components[array_pop($open)]['end'] = $end;
            }
        }

        return $components;
    }

    /**
     * Each line is whole HTML: a span over several lines ({# … #}, a component) is closed at the end of each line and
     * opened again on the next, after its indentation.
     *
     * @param string $highlighted the HTML of CodeHighlighter::highlight()
     * @param string $code        what it was made of
     * @param string $language    twig, blade
     *
     * @return list<string>
     */
    public static function lines(string $highlighted, string $code, string $language): array
    {
        $starts = $ends = [];
        foreach (self::components($code, $language) as $component) {
            $starts[$component['start']] = \sprintf('<span data-tag="%s" data-name="%s">', $component['place'], $component['name']);
            $ends[$component['end']] = ($ends[$component['end']] ?? 0) + 1;
        }

        $lines = [];
        $line = '';
        // The spans open at the position: the components, and the token inside them
        $components = $tokens = [];
        $offset = 0;
        $indented = false;
        $open = static function () use (&$line, &$components, &$tokens, &$indented): void {
            if (!$indented) {
                $line .= implode('', $components).implode('', $tokens);
                $indented = true;
            }
        };
        preg_match_all('/<span[^>]*>|<\/span>|&[#\w]+;|[^<&]/s', $highlighted, $parts);
        foreach ($parts[0] as $part) {
            if (str_starts_with($part, '<span')) {
                $tokens[] = $part;
                $line .= $indented ? $part : '';

                continue;
            }
            if ('</span>' === $part) {
                array_pop($tokens);
                $line .= $indented ? $part : '';

                continue;
            }
            if (isset($ends[$offset]) || isset($starts[$offset])) {
                $line .= $indented ? str_repeat('</span>', \count($tokens) + \count($components)) : '';
                $indented = false;
                $components = \array_slice($components, 0, max(0, \count($components) - ($ends[$offset] ?? 0)));
                if (isset($starts[$offset])) {
                    $components[] = $starts[$offset];
                }
            }
            $character = '&' === $part[0] ? html_entity_decode($part, \ENT_QUOTES | \ENT_HTML5, 'UTF-8') : $part;
            $offset += \strlen($character);
            if ("\n" === $character) {
                $lines[] = $line.($indented ? str_repeat('</span>', \count($tokens) + \count($components)) : '');
                $line = '';
                $indented = false;
            } elseif (!$indented && ' ' !== $character && "\t" !== $character) {
                $open();
                $line .= $part;
            } else {
                $line .= $part;
            }
        }
        $lines[] = $line.($indented ? str_repeat('</span>', \count($tokens) + \count($components)) : '');

        return $lines;
    }
}
