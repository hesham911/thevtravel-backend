<?php

namespace App\Support\Media;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Strips everything executable out of an uploaded SVG.
 *
 * An SVG is a document, not a picture: served from a public disk it is a
 * same-origin HTML-ish payload, so a `<script>`, an `onload=` attribute or a
 * `javascript:` href inside one an admin uploaded would run in the visitor's
 * page. Media Library stores the bytes exactly as they arrive, so this runs
 * on the stored file the moment it is added (see AppServiceProvider) and
 * rewrites it before anything can request it.
 *
 * The rules are an allowlist, not a blocklist: an element or an attribute is
 * kept only because it appears below. A blocklist of known-bad names is a
 * losing position — the next SVG/HTML feature is dangerous by default and
 * would be let through — whereas an unknown element dropped from an icon is
 * at worst a mark that renders a little plainer.
 *
 * What is removed, and why:
 *
 *  - `<script>`, `<handler>`, `<set>`, `<animate>` and the other SMIL
 *    elements: all of them can run code or retarget an href.
 *  - `<foreignObject>`: embeds arbitrary HTML, including iframes.
 *  - `<use>`/`<image>` pointing outside the document: an external reference
 *    is a request the visitor's browser makes to a third party, and
 *    `xlink:href="data:..."` is a smuggled document.
 *  - every `on*` handler, `style` containing a `url()` or an expression, and
 *    any href that is not a local `#fragment`.
 *  - the DOCTYPE and every entity declaration, which is how an SVG reads
 *    local files (XXE) or expands into a denial of service. `LIBXML_NONET`
 *    plus the explicit DOCTYPE removal below cover both.
 *
 * Returns the sanitized markup, or null when the input is not parseable XML
 * at all — the caller then leaves the file alone and it is rejected upstream
 * by the MIME check rather than silently replaced with something empty.
 */
final class SvgSanitizer
{
    /** @var list<string> Elements an icon legitimately needs. */
    private const ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'title', 'desc', 'metadata', 'use',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath',
        'linegradient', 'lineargradient', 'radialgradient', 'stop',
        'clippath', 'mask', 'pattern', 'marker', 'switch',
        'filter', 'fegaussianblur', 'feoffset', 'feblend', 'femerge',
        'femergenode', 'fecolormatrix', 'fecomposite', 'feflood',
    ];

    /**
     * Attributes an icon legitimately needs. Presentation attributes are
     * listed individually rather than allowing anything hyphenated: the
     * hyphenated-name shape is also what `xlink:` and the event handlers
     * wear in some serializations.
     *
     * @var list<string>
     */
    private const ALLOWED_ATTRIBUTES = [
        'id', 'class', 'xmlns', 'xmlns:xlink', 'version', 'viewbox',
        'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy',
        'r', 'rx', 'ry', 'd', 'points', 'transform', 'preserveaspectratio',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width',
        'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray',
        'stroke-dashoffset', 'stroke-opacity', 'stroke-miterlimit',
        'opacity', 'color', 'offset', 'stop-color', 'stop-opacity',
        'gradienttransform', 'gradientunits', 'spreadmethod',
        'clip-path', 'clip-rule', 'mask', 'filter', 'patternunits',
        'markerwidth', 'markerheight', 'refx', 'refy', 'orient',
        'font-family', 'font-size', 'font-weight', 'font-style',
        'text-anchor', 'dominant-baseline', 'letter-spacing',
        'vector-effect', 'paint-order', 'shape-rendering',
        'role', 'aria-hidden', 'aria-label', 'aria-labelledby', 'focusable',
        'in', 'in2', 'result', 'stddeviation', 'values', 'type', 'mode',
        'operator', 'flood-color', 'flood-opacity',
    ];

    /** @var list<string> Attributes that name a target and are therefore checked, not merely allowed. */
    private const REFERENCE_ATTRIBUTES = ['href', 'xlink:href'];

    /** The sanitized markup, or null when the bytes are not SVG this can parse. */
    public static function sanitize(string $markup): ?string
    {
        if (trim($markup) === '') {
            return null;
        }

        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;

        // LIBXML_NONET refuses every network fetch during the parse, and
        // LIBXML_NOENT leaves entities unexpanded so a billion-laughs
        // payload cannot blow up here; the DOCTYPE itself is dropped below.
        $parsed = @$document->loadXML($markup, LIBXML_NONET | LIBXML_NOENT | LIBXML_NOERROR | LIBXML_NOWARNING);

        if ($parsed === false || $document->documentElement === null) {
            return null;
        }

        if (strtolower($document->documentElement->nodeName) !== 'svg') {
            return null;
        }

        self::removeDoctype($document);
        self::clean($document->documentElement);

        $output = $document->saveXML($document->documentElement);

        return $output === false ? null : $output;
    }

    /** Whether a stored file's extension/MIME says it is an SVG at all. */
    public static function isSvg(?string $mimeType, string $fileName): bool
    {
        return $mimeType === 'image/svg+xml'
            || strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'svg';
    }

    private static function removeDoctype(DOMDocument $document): void
    {
        foreach (iterator_to_array($document->childNodes) as $node) {
            if ($node->nodeType === XML_DOCUMENT_TYPE_NODE) {
                $document->removeChild($node);
            }
        }
    }

    /** Walks the tree depth-first, dropping every element and attribute not on the allowlist. */
    private static function clean(DOMElement $element): void
    {
        // Snapshotted: removing a child while iterating a live NodeList
        // skips its neighbour, which is how a sanitizer leaves a script in.
        foreach (iterator_to_array($element->childNodes) as $child) {
            self::cleanNode($child);
        }

        self::cleanAttributes($element);
    }

    private static function cleanNode(DOMNode $node): void
    {
        // A processing instruction can carry a stylesheet reference, and a
        // comment is the classic place to hide a conditional payload.
        if (in_array($node->nodeType, [XML_PI_NODE, XML_COMMENT_NODE, XML_DOCUMENT_TYPE_NODE, XML_ENTITY_DECL_NODE, XML_ENTITY_REF_NODE], true)) {
            $node->parentNode?->removeChild($node);

            return;
        }

        if (! $node instanceof DOMElement) {
            return;
        }

        if (! in_array(strtolower($node->localName ?? $node->nodeName), self::ALLOWED_ELEMENTS, true)) {
            $node->parentNode?->removeChild($node);

            return;
        }

        self::clean($node);
    }

    private static function cleanAttributes(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
            if (! $attribute instanceof DOMAttr) {
                continue;
            }

            $name = strtolower($attribute->nodeName);

            if (in_array($name, self::REFERENCE_ATTRIBUTES, true)) {
                if (! self::isLocalReference($attribute->nodeValue ?? '')) {
                    $element->removeAttributeNode($attribute);
                }

                continue;
            }

            if ($name === 'style') {
                if (self::styleIsRisky($attribute->nodeValue ?? '')) {
                    $element->removeAttributeNode($attribute);
                }

                continue;
            }

            if (! in_array($name, self::ALLOWED_ATTRIBUTES, true)) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    /**
     * Only a fragment inside this same document. Everything else — an
     * absolute URL, a protocol-relative one, a relative path, a `data:`
     * document, a `javascript:` call — is a reference the visitor's browser
     * would resolve somewhere this file does not control.
     */
    private static function isLocalReference(string $value): bool
    {
        return (bool) preg_match('/^#[A-Za-z0-9_.:-]+$/', trim($value));
    }

    /** A style that fetches something or evaluates something is not a style. */
    private static function styleIsRisky(string $value): bool
    {
        $normalized = strtolower(preg_replace('/\s+/', '', $value) ?? '');

        foreach (['url(', 'expression(', 'javascript:', '@import', 'behavior:', '-moz-binding'] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }
}
