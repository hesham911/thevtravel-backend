<?php

namespace Tests\Unit\Support\Media;

use App\Support\Media\SvgSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An uploaded SVG is served from a public disk, which makes it a same-origin
 * document rather than a picture: anything executable left inside one an
 * administrator uploaded would run in the visitor's page. These cases are the
 * payloads that matter, and the shapes an ordinary icon must survive.
 */
class SvgSanitizerTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> label => the markup that must not survive */
    public static function dangerousMarkupProvider(): array
    {
        return [
            'inline script' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><path d="M0 0h1v1H0z"/></svg>', 'script'],
            'event handler' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><path d="M0 0h1v1H0z"/></svg>', 'onload'],
            'nested event handler' => ['<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1H0z" onmouseover="alert(1)"/></svg>', 'onmouseover'],
            'foreign object' => ['<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><iframe src="https://evil.test"></iframe></foreignObject></svg>', 'foreignObject'],
            'javascript href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:alert(1)"><path d="M0 0h1v1H0z"/></a></svg>', 'javascript:'],
            'external use reference' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="https://evil.test/x.svg#a"/></svg>', 'evil.test'],
            'data uri reference' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="data:image/svg+xml;base64,AAAA"/></svg>', 'data:'],
            'animated href' => ['<svg xmlns="http://www.w3.org/2000/svg"><animate attributeName="href" to="javascript:alert(1)"/></svg>', 'animate'],
            'style url fetch' => ['<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1H0z" style="fill:url(https://evil.test/x)"/></svg>', 'evil.test'],
            'processing instruction stylesheet' => ['<?xml version="1.0"?><?xml-stylesheet href="https://evil.test/x.css"?><svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1H0z"/></svg>', 'evil.test'],
        ];
    }

    #[DataProvider('dangerousMarkupProvider')]
    public function test_it_strips_executable_and_external_payloads(string $markup, string $forbidden): void
    {
        $sanitized = SvgSanitizer::sanitize($markup);

        $this->assertIsString($sanitized, 'The payload is valid XML, so it must be sanitized rather than rejected.');
        $this->assertStringNotContainsStringIgnoringCase($forbidden, $sanitized);
    }

    public function test_it_keeps_an_ordinary_icon_intact(): void
    {
        $icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">'
            .'<title>Padlock</title>'
            .'<rect x="3" y="11" width="18" height="11" rx="2"/>'
            .'<path d="M7 11V7a5 5 0 0 1 10 0v4"/>'
            .'</svg>';

        $sanitized = SvgSanitizer::sanitize($icon);

        $this->assertIsString($sanitized);

        foreach (['viewBox="0 0 24 24"', 'stroke="currentColor"', '<title>Padlock</title>', '<rect', '<path', 'stroke-linecap="round"', 'aria-hidden="true"'] as $kept) {
            $this->assertStringContainsString($kept, $sanitized, "Sanitizing must not strip {$kept} from a legitimate icon.");
        }
    }

    public function test_it_keeps_a_gradient_referenced_by_fragment(): void
    {
        $icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
            .'<defs><linearGradient id="g"><stop offset="0" stop-color="#fd5400"/><stop offset="1" stop-color="#011947"/></linearGradient></defs>'
            .'<path d="M0 0h24v24H0z" fill="url(#g)"/>'
            .'</svg>';

        $sanitized = SvgSanitizer::sanitize($icon);

        $this->assertIsString($sanitized);
        $this->assertStringContainsString('linearGradient', $sanitized);
        // `fill` is a presentation attribute, not a reference attribute: a
        // local fragment in it is how every gradient is applied.
        $this->assertStringContainsString('url(#g)', $sanitized);
    }

    public function test_it_removes_the_doctype_and_entity_declarations(): void
    {
        $payload = '<?xml version="1.0"?>'
            .'<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            .'<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1H0z"/></svg>';

        $sanitized = SvgSanitizer::sanitize($payload);

        $this->assertIsString($sanitized);
        $this->assertStringNotContainsStringIgnoringCase('DOCTYPE', $sanitized);
        $this->assertStringNotContainsStringIgnoringCase('ENTITY', $sanitized);
        $this->assertStringNotContainsString('/etc/passwd', $sanitized);
    }

    /**
     * Null, not an empty document: a file that is not an SVG must be refused
     * by the upload's MIME validation, and silently replacing it with
     * something blank would hide that it was never an icon.
     */
    public function test_it_refuses_markup_that_is_not_an_svg(): void
    {
        $this->assertNull(SvgSanitizer::sanitize(''));
        $this->assertNull(SvgSanitizer::sanitize('not xml at all'));
        $this->assertNull(SvgSanitizer::sanitize('<html><body><script>alert(1)</script></body></html>'));
    }

    public function test_it_recognises_svg_by_mime_type_or_extension(): void
    {
        $this->assertTrue(SvgSanitizer::isSvg('image/svg+xml', 'icon.bin'));
        $this->assertTrue(SvgSanitizer::isSvg(null, 'icon.SVG'));
        $this->assertFalse(SvgSanitizer::isSvg('image/png', 'icon.png'));
    }
}
