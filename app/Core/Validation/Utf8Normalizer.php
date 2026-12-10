<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation;

use Normalizer;

/**
 * Rejects invalid UTF-8 and strips the bidirectional control characters used to disguise text.
 *
 * Bidi controls are a display attack rather than an encoding one: U+202E RIGHT-TO-LEFT
 * OVERRIDE can make `evil.exe` render as `exe.live`, or reorder a phone number inside a
 * sentence. They have no legitimate place in a title, a name or a tag, so they are removed
 * before any rule or storage sees the value.
 *
 * The string is normalised to NFC when the intl extension is available and left alone
 * otherwise: normalisation changes how the text is *encoded*, never whether it is valid,
 * so the absence of intl must not reject a legitimate value.
 */
final class Utf8Normalizer
{
    private const BIDI_CONTROLS = '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /**
     * @return string|null The cleaned value, or null when the input is not valid UTF-8.
     */
    public function normalize(string $value): ?string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $clean = preg_replace(self::BIDI_CONTROLS, '', $value) ?? $value;

        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($clean, Normalizer::FORM_C);

            if (is_string($normalized)) {
                return $normalized;
            }
        }

        return $clean;
    }
}
