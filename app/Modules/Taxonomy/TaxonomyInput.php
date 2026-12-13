<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Taxonomy;

/**
 * A topic or collection draft, validated.
 *
 * Topics and collections are per-locale: a German topic named "Passwort" and an English one named
 * "Password" are different rows with different slugs, because their pages are different URLs and their
 * names are not translations of a single stored string.
 */
final readonly class TaxonomyInput
{
    public const MIN_NAME = 2;

    public const MAX_NAME = 160;

    public const MAX_SLUG = 120;

    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * @throws TaxonomyRejected
     */
    public function __construct(
        public string $name,
        public string $locale,
        public ?string $slug = null,
        public ?string $description = null,
    ) {
        $length = mb_strlen(trim($this->name));

        if ($length < self::MIN_NAME) {
            throw TaxonomyRejected::because('a name needs at least ' . self::MIN_NAME . ' characters');
        }

        if ($length > self::MAX_NAME) {
            throw TaxonomyRejected::because('a name may be at most ' . self::MAX_NAME . ' characters');
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $this->name) === 1) {
            throw TaxonomyRejected::because('a name must not contain control characters');
        }

        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $this->locale) !== 1) {
            throw TaxonomyRejected::because('the locale is not a valid language tag');
        }

        if ($this->slug !== null) {
            self::assertSlug($this->slug);
        }
    }

    /**
     * @throws TaxonomyRejected
     */
    public static function assertSlug(string $slug): void
    {
        if ($slug === '' || strlen($slug) > self::MAX_SLUG) {
            throw TaxonomyRejected::because('a slug needs 1 to ' . self::MAX_SLUG . ' characters');
        }

        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw TaxonomyRejected::because('a slug may contain only lowercase letters, digits and single hyphens');
        }
    }

    /**
     * Derive a slug. Accents are mapped explicitly, because iconv's TRANSLIT is missing on some
     * builds and would turn "für" into "f-r".
     */
    public static function slugFrom(string $name): string
    {
        $ascii = strtr($name, [
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'å' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);

        $ascii = preg_replace('/[^\x20-\x7E]/', '', $ascii) ?? '';
        $slug = strtolower($ascii);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return substr($slug, 0, self::MAX_SLUG);
    }
}
