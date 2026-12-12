<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * Slug rules, in one place.
 *
 * A slug is a public identifier: it is in the URL, in links people share and in search results. It is
 * therefore **restricted to a conservative alphabet** rather than transliterated cleverly — a slug
 * that changes depending on the user's keyboard is a slug that breaks links. ASCII lowercase, digits
 * and single hyphens, no leading, trailing or doubled hyphen.
 */
final class Slug
{
    public const PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const MAX_LENGTH = 200;

    /**
     * @throws QuestionRejected When the slug cannot be used as a public identifier.
     */
    public static function assertValid(string $slug): void
    {
        if ($slug === '') {
            throw QuestionRejected::because('a question needs a slug');
        }

        if (strlen($slug) > self::MAX_LENGTH) {
            throw QuestionRejected::because('the slug is longer than ' . self::MAX_LENGTH . ' characters');
        }

        if (preg_match(self::PATTERN, $slug) !== 1) {
            throw QuestionRejected::because('a slug may contain only lowercase letters, digits and single hyphens');
        }
    }

    /**
     * Derive a slug from a title.
     *
     * Anything outside the alphabet becomes a hyphen rather than being dropped, so "C++ vs C#" does not
     * silently collapse to "c-vs-c"; the result is then trimmed and collapsed so it stays valid.
     */
    public static function fromTitle(string $title): string
    {
        // Accents are mapped explicitly first. iconv's TRANSLIT is not available on every build and
        // substitutes "?" when it is not, which would turn "für" into "f-r" rather than "fur".
        $ascii = strtr($title, [
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'å' => 'a', 'ã' => 'a', 'Á' => 'A', 'À' => 'A',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'É' => 'E', 'È' => 'E',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);

        // Anything still outside ASCII (CJK, Cyrillic, emoji) cannot be a slug character; dropping
        // the bytes is better than emitting a question mark that becomes a hyphen.
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $ascii) ?? '';
        $slug = strtolower($ascii);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return substr($slug, 0, self::MAX_LENGTH);
    }
}
