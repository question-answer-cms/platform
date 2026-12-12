<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use QuestionAnswer\Contracts\Rendering\SafeHtml;

/**
 * The only producer of `SafeHtml` from user markup.
 *
 * The allow-list is a **list of what survives**, not a list of what is removed: an element or
 * attribute the sanitizer has never heard of is dropped. That is the direction that fails safe — a
 * blocklist is always one new tag or one new attribute behind the browsers.
 *
 * URLs are checked after decoding, not before: `&#106;avascript:` and `java\0script:` are the same
 * scheme to a browser, so the value is validated by scheme allow-list (`http`, `https`, `mailto` for
 * links, `https` and relative paths for images) and anything else becomes no attribute at all.
 *
 * The result is parsed and re-serialised rather than filtered by regular expression. HTML is not a
 * regular language; a regex-based sanitizer is a bypass generator.
 */
final class HtmlSanitizer
{
    /**
     * Elements that may survive, with the attributes each may carry.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED = [
        'p' => [],
        'br' => [],
        'hr' => [],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'u' => [],
        's' => [],
        'del' => [],
        'ins' => [],
        'code' => [],
        'pre' => [],
        'blockquote' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'h1' => [],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'h5' => [],
        'h6' => [],
        'a' => ['href', 'rel'],
        'img' => ['src', 'alt', 'width', 'height'],
        'table' => [],
        'thead' => [],
        'tbody' => [],
        'tr' => [],
        'th' => ['colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
        'sup' => [],
        'sub' => [],
    ];

    /**
     * Elements removed with their contents: unwrapping them would promote their children.
     *
     * @var list<string>
     */
    public const DROPPED_WITH_CHILDREN = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta', 'base', 'svg', 'math'];

    public function sanitize(string $html): SafeHtml
    {
        if (trim($html) === '') {
            return SafeHtml::fromSanitized('');
        }

        $document = new DOMDocument('1.0', 'UTF-8');

        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"?><div id="qa-sanitizer-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            // Unparseable input yields nothing rather than the original string.
            return SafeHtml::fromSanitized('');
        }

        // getElementById() needs a DTD-declared ID; the wrapper is simply the first div.
        $root = $document->getElementsByTagName('div')->item(0);

        if (!$root instanceof DOMElement) {
            return SafeHtml::fromSanitized('');
        }

        $this->cleanChildren($root);

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $document->saveHTML($child);
        }

        return SafeHtml::fromSanitized($output);
    }

    private function cleanChildren(DOMNode $node): void
    {
        // Removing or unwrapping a node promotes its children *behind* the cursor, so the walk
        // repeats until a pass changes nothing. Without that, "<div><script/></div>" would keep a
        // promoted script that the cursor had already passed.
        for ($pass = 0; $pass < 10; $pass++) {
            $changed = false;
            $child = $node->firstChild;

            while ($child !== null) {
                $next = $child->nextSibling;

                if ($child instanceof DOMElement) {
                    $tag = strtolower($child->nodeName);

                    if (in_array($tag, self::DROPPED_WITH_CHILDREN, true)) {
                        $node->removeChild($child);
                        $changed = true;
                    } elseif (!array_key_exists($tag, self::ALLOWED)) {
                        // Unknown element: keep its text, drop the element.
                        $this->unwrap($child);
                        $changed = true;
                    } else {
                        $this->cleanAttributes($child, $tag);
                        $this->cleanChildren($child);
                    }
                } elseif ($child->nodeType === XML_COMMENT_NODE) {
                    $node->removeChild($child);
                    $changed = true;
                }

                $child = $next;
            }

            if (!$changed) {
                return;
            }
        }
    }

    private function cleanAttributes(DOMElement $element, string $tag): void
    {
        $allowed = self::ALLOWED[$tag];
        $removals = [];

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);

            if (!in_array($name, $allowed, true)) {
                $removals[] = $attribute->nodeName;

                continue;
            }

            $value = trim($attribute->nodeValue ?? '');

            if ($name === 'href' || $name === 'src') {
                $safe = $this->safeUrl($value, $name === 'src');
                $safe === null ? $removals[] = $attribute->nodeName : $element->setAttribute($name, $safe);
            }
        }

        foreach ($removals as $name) {
            $element->removeAttribute($name);
        }

        if ($tag === 'a' && $element->hasAttribute('href')) {
            // A link that opens in a new context is a different page's code running beside ours.
            $element->setAttribute('rel', 'nofollow noopener noreferrer');
        }
    }

    private function safeUrl(string $value, bool $isImage): ?string
    {
        // Strip control characters and whitespace that browsers ignore when resolving a scheme.
        $normalised = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $value) ?? '');

        if ($normalised === '') {
            return null;
        }

        if (str_starts_with($normalised, '//')) {
            // Protocol-relative: allowed only as https.
            return 'https:' . $value;
        }

        if (str_starts_with($normalised, '/') || str_starts_with($normalised, '#')) {
            return $value;
        }

        $schemes = $isImage ? ['https://'] : ['https://', 'http://', 'mailto:'];

        foreach ($schemes as $scheme) {
            if (str_starts_with($normalised, $scheme)) {
                return $value;
            }
        }

        return null;
    }

    private function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }
}
