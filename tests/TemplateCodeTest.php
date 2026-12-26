<?php

namespace Typefoundry\Letterpress\Preview\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Typefoundry\Letterpress\Highlight\CodeHighlighter;
use Typefoundry\Letterpress\Preview\TemplateCode;

final class TemplateCodeTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('templates')]
    public function testTheComponentsOfATemplate(string $code, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (array $component): string => substr($code, $component['start'], $component['end'] - $component['start']),
            TemplateCode::components($code, 'twig'),
        ));
    }

    public function testPhpIsCodeInBladeAndTextInTwig(): void
    {
        $names = static fn (string $code, string $language): array => array_column(TemplateCode::components($code, $language), 'name');

        // An example of PHP code in an e-mail, not closed: the tags after it are tags
        self::assertSame(['Html', 'Hr'], $names("{% set code %}\n<?php\n\nrun();\n{% endset %}\n<Html><Hr /></Html>", 'twig'));
        self::assertSame(['Hr'], $names('<?php $a = "<Text>"; ?>@php $b = "<Text>"; @endphp<Hr />', 'blade'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function templates(): iterable
    {
        yield 'nested' => ['<Row><Column>a</Column><Column/></Row>', ['<Row><Column>a</Column><Column/></Row>', '<Column>a</Column>', '<Column/>']];
        yield 'the same inside' => ['<Box><Box>a</Box></Box>', ['<Box><Box>a</Box></Box>', '<Box>a</Box>']];
        yield 'a prefix' => ['<twig:Text>a</twig:Text><mail:Hr />', ['<twig:Text>a</twig:Text>', '<mail:Hr />']];
        yield 'HTML' => ['<p><TABLE><A href="/">a</A></TABLE></p>', ['<A href="/">a</A>']];
        yield 'expressions' => ['<Text :a="$b->c > 1" b="{{ $d["x"] }}">a</Text>', ['<Text :a="$b->c > 1" b="{{ $d["x"] }}">a</Text>']];
        yield 'an address' => ['<Img src=\'https://example.com/a.png\' /><Hr />', ['<Img src=\'https://example.com/a.png\' />', '<Hr />']];
        yield 'comments' => ['{# <Text> #}{{-- <Text> --}}<Hr />', ['<Hr />']];
        yield 'verbatim' => ['{% verbatim %}<Text>{% endverbatim %}<Hr />', ['<Hr />']];
        yield 'a slot is of its component' => ['<Card><Slot name="footer"><Hr /></Slot></Card>', ['<Card><Slot name="footer"><Hr /></Slot></Card>', '<Hr />']];
    }

    public function testEachLineIsWholeHtmlAndNothingIsLost(): void
    {
        $code = "{# Two\n   lines #}\n<Card title=\"Ann & Co\">\n    <Text\n      class=\"a\"\n    >Привет, {{ name }}</Text>\n\n</Card>";
        foreach (['twig', 'blade'] as $language) {
            $lines = TemplateCode::lines(CodeHighlighter::highlight($code, $language), $code, $language);

            self::assertSame($code, html_entity_decode(strip_tags(implode("\n", $lines)), \ENT_QUOTES | \ENT_HTML5));
            foreach ($lines as $line) {
                self::assertSame(substr_count($line, '<span'), substr_count($line, '</span>'), $line);
            }
            // The indentation is outside of the tag
            self::assertStringStartsWith('    <span data-tag="', $lines[3]);
            self::assertStringContainsString('data-name="Card"', $lines[3]);
            self::assertStringContainsString('data-name="Text"', $lines[5]);
            self::assertStringNotContainsString('data-name="Text"', $lines[7]);
        }
    }
}
