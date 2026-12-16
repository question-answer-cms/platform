<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

/**
 * Language-aware text normalization for per-locale search indexing and querying (I18N-008).
 *
 * Intentionally separate from display collation (docs/I18N.md): search normalization folds case,
 * diacritics and script-specific variants so queries match naturally within a locale without
 * altering display sort order. Works with or without the optional PHP intl extension so shared
 * hosting environments behave consistently.
 */
final class LocaleTextNormalizer
{
    public const MAX_LOCALE_LENGTH = 35;

    /**
     * BCP 47 subset accepted by docs/I18N.md (SEC-C-07).
     */
    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,3}$/i';

    /**
     * Unicode bidirectional control characters stripped from input (docs/I18N.md).
     */
    private const BIDI_CONTROLS_PATTERN = '/[\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u';

    /**
     * Fallback Latin diacritic and ligature map used when ext-intl Normalizer is unavailable
     * or for characters that do not decompose under NFD (e.g. ø, ł, đ, æ, œ, ß).
     *
     * @var array<string, string>
     */
    private const LATIN_FOLD_MAP = [
        'ß' => 'ss',
        'æ' => 'ae',
        'œ' => 'oe',
        'ø' => 'o',
        'ł' => 'l',
        'đ' => 'd',
        'ð' => 'd',
        'þ' => 'th',
        'ı' => 'i',
        'à' => 'a',
        'á' => 'a',
        'â' => 'a',
        'ã' => 'a',
        'ä' => 'a',
        'å' => 'a',
        'ā' => 'a',
        'ă' => 'a',
        'ą' => 'a',
        'ç' => 'c',
        'ć' => 'c',
        'ĉ' => 'c',
        'ċ' => 'c',
        'č' => 'c',
        'ď' => 'd',
        'è' => 'e',
        'é' => 'e',
        'ê' => 'e',
        'ë' => 'e',
        'ē' => 'e',
        'ĕ' => 'e',
        'ė' => 'e',
        'ę' => 'e',
        'ě' => 'e',
        'ĝ' => 'g',
        'ğ' => 'g',
        'ġ' => 'g',
        'ģ' => 'g',
        'ĥ' => 'h',
        'ħ' => 'h',
        'ì' => 'i',
        'í' => 'i',
        'î' => 'i',
        'ï' => 'i',
        'ĩ' => 'i',
        'ī' => 'i',
        'ĭ' => 'i',
        'į' => 'i',
        'ĵ' => 'j',
        'ķ' => 'k',
        'ĺ' => 'l',
        'ļ' => 'l',
        'ľ' => 'l',
        'ŀ' => 'l',
        'ñ' => 'n',
        'ń' => 'n',
        'ņ' => 'n',
        'ň' => 'n',
        'ò' => 'o',
        'ó' => 'o',
        'ô' => 'o',
        'õ' => 'o',
        'ö' => 'o',
        'ō' => 'o',
        'ŏ' => 'o',
        'ő' => 'o',
        'ŕ' => 'r',
        'ŗ' => 'r',
        'ř' => 'r',
        'ś' => 's',
        'ŝ' => 's',
        'ş' => 's',
        'š' => 's',
        'ţ' => 't',
        'ť' => 't',
        'ŧ' => 't',
        'ù' => 'u',
        'ú' => 'u',
        'û' => 'u',
        'ü' => 'u',
        'ũ' => 'u',
        'ū' => 'u',
        'ŭ' => 'u',
        'ů' => 'u',
        'ű' => 'u',
        'ų' => 'u',
        'ŵ' => 'w',
        'ý' => 'y',
        'ÿ' => 'y',
        'ŷ' => 'y',
        'ź' => 'z',
        'ż' => 'z',
        'ž' => 'z',
    ];

    /**
     * German-specific umlaut and eszett expansions (ä->ae, ö->oe, ü->ue, ß->ss).
     *
     * @var array<string, string>
     */
    private const GERMAN_MAP = [
        'ß' => 'ss',
        'ä' => 'ae',
        'ö' => 'oe',
        'ü' => 'ue',
    ];

    /**
     * Greek final sigma and tonos/dialytika folding.
     *
     * @var array<string, string>
     */
    private const GREEK_MAP = [
        'ς' => 'σ',
        'ά' => 'α',
        'έ' => 'ε',
        'ή' => 'η',
        'ί' => 'ι',
        'ϊ' => 'ι',
        'ΐ' => 'ι',
        'ό' => 'ο',
        'ύ' => 'υ',
        'ϋ' => 'υ',
        'ΰ' => 'υ',
        'ώ' => 'ω',
    ];

    /**
     * Arabic letter and digit normalization map.
     *
     * @var array<string, string>
     */
    private const ARABIC_MAP = [
        'أ' => 'ا',
        'إ' => 'ا',
        'آ' => 'ا',
        'ٱ' => 'ا',
        'ة' => 'ه',
        'ى' => 'ي',
        '٠' => '0',
        '١' => '1',
        '٢' => '2',
        '٣' => '3',
        '٤' => '4',
        '٥' => '5',
        '٦' => '6',
        '٧' => '7',
        '٨' => '8',
        '٩' => '9',
        '۰' => '0',
        '۱' => '1',
        '۲' => '2',
        '۳' => '3',
        '۴' => '4',
        '۵' => '5',
        '۶' => '6',
        '۷' => '7',
        '۸' => '8',
        '۹' => '9',
    ];

    /**
     * Languages whose scripts commonly carry meaningful 2-character search tokens.
     *
     * @var list<string>
     */
    private const SHORT_TOKEN_LANGUAGES = ['ar', 'el', 'he', 'ja', 'ko', 'zh'];

    /**
     * Validate and canonicalize a BCP 47 locale tag (e.g. "pt-br" -> "pt-BR", "sr-latn-rs" -> "sr-Latn-RS").
     *
     * @throws SearchRejected When the locale tag is malformed or exceeds MAX_LOCALE_LENGTH.
     */
    public static function canonicalLocale(string $locale): string
    {
        if (
            $locale === ''
            || strlen($locale) > self::MAX_LOCALE_LENGTH
            || preg_match(self::LOCALE_PATTERN, $locale) !== 1
        ) {
            throw SearchRejected::because('locale tag is not valid');
        }

        $subtags = explode('-', $locale);
        $canonical = [strtolower($subtags[0])];

        for ($i = 1, $count = count($subtags); $i < $count; $i++) {
            $subtag = $subtags[$i];
            $length = strlen($subtag);

            if ($length === 4 && ctype_alpha($subtag)) {
                $canonical[] = ucfirst(strtolower($subtag));
            } elseif ($length === 2 && ctype_alpha($subtag)) {
                $canonical[] = strtoupper($subtag);
            } else {
                $canonical[] = strtolower($subtag);
            }
        }

        return implode('-', $canonical);
    }

    /**
     * Extract the lowercase primary language subtag from a validated locale tag.
     *
     * @throws SearchRejected When the locale tag is invalid.
     */
    public static function primaryLanguage(string $locale): string
    {
        $canonical = self::canonicalLocale($locale);
        $dash = strpos($canonical, '-');

        return $dash === false ? $canonical : substr($canonical, 0, $dash);
    }

    /**
     * Normalize text for search indexing or querying in the given locale.
     *
     * @throws SearchRejected When the locale tag is invalid.
     */
    public function normalize(string $text, string $locale): string
    {
        $language = self::primaryLanguage($locale);

        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? $text;
        $text = preg_replace(self::BIDI_CONTROLS_PATTERN, '', $text) ?? $text;

        if (class_exists(\Normalizer::class)) {
            $nfc = \Normalizer::normalize($text, \Normalizer::FORM_C);

            if (is_string($nfc)) {
                $text = $nfc;
            }
        }

        $text = match ($language) {
            'tr', 'az' => $this->normalizeTurkic($text),
            'de' => $this->normalizeGerman($text),
            'ar' => $this->normalizeArabic($text),
            'el' => $this->normalizeGreek($text),
            'ja' => $this->normalizeJapanese($text),
            default => $this->normalizeLatinDefault($text),
        };

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Split text into deterministic, deduplicated, language-normalized search terms.
     *
     * @return list<string>
     *
     * @throws SearchRejected When the locale tag is invalid.
     */
    public function tokenize(string $text, string $locale, int $maxTerms = 8): array
    {
        $language = self::primaryLanguage($locale);
        $normalized = $this->normalize($text, $locale);

        if ($normalized === '') {
            return [];
        }

        $parts = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [];
        }

        $minLength = in_array($language, self::SHORT_TOKEN_LANGUAGES, true) ? 2 : 3;
        $terms = [];

        foreach ($parts as $part) {
            if (mb_strlen($part, 'UTF-8') >= $minLength) {
                $terms[] = $part;
            }
        }

        return array_slice(array_values(array_unique($terms)), 0, max(1, $maxTerms));
    }

    private function normalizeTurkic(string $text): string
    {
        // Turkish/Azerbaijani dotted and dotless I must fold before generic lowercasing
        // so "İSTANBUL" becomes "istanbul" (not "i\u{0307}stanbul") and "IĞDIR" becomes "igdir".
        $text = strtr($text, ['İ' => 'i', 'I' => 'ı']);
        $text = mb_strtolower($text, 'UTF-8');

        return $this->foldLatinDiacritics($text);
    }

    private function normalizeGerman(string $text): string
    {
        $text = str_replace('ẞ', 'ß', $text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, self::GERMAN_MAP);

        return $this->foldLatinDiacritics($text);
    }

    private function normalizeArabic(string $text): string
    {
        // Strip harakat/tashkeel diacritics and tatweel (kashida).
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]+/u', '', $text) ?? $text;
        $text = strtr($text, self::ARABIC_MAP);

        return mb_strtolower($text, 'UTF-8');
    }

    private function normalizeGreek(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        return strtr($text, self::GREEK_MAP);
    }

    private function normalizeJapanese(string $text): string
    {
        $text = mb_convert_kana($text, 'asKV', 'UTF-8');

        return mb_strtolower($text, 'UTF-8');
    }

    private function normalizeLatinDefault(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        return $this->foldLatinDiacritics($text);
    }

    private function foldLatinDiacritics(string $text): string
    {
        $text = strtr($text, self::LATIN_FOLD_MAP);

        if (class_exists(\Normalizer::class)) {
            $nfd = \Normalizer::normalize($text, \Normalizer::FORM_D);

            if (is_string($nfd)) {
                $text = preg_replace('/\p{Mn}+/u', '', $nfd) ?? $nfd;
            }
        }

        return $text;
    }
}
