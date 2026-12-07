<?php
/**
 * Language normalization for the `lang` parameter (Phase 2 follow-up:
 * multilingual support).
 *
 * Pure PHP (WordPress-free). Clients address languages the way their URLs do
 * (Polylang slugs like `fr`) or the way HBook keys them (locales like
 * `fr_FR`); both resolve to the canonical locale. Everything downstream
 * (HBook translation helpers, request locale, reservation lang) speaks
 * locale.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class LanguageResolver
{
    /**
     * Resolve a requested language (slug or locale) to its locale.
     *
     * @param list<array{slug: string, locale: string}> $languages active languages
     * @return string|null locale, or null when the language is not active
     */
    public static function normalize(array $languages, string $lang): ?string
    {
        $lang = trim($lang);
        if ($lang === '') {
            return null;
        }
        foreach ($languages as $language) {
            $slug = (string) ($language['slug'] ?? '');
            $locale = (string) ($language['locale'] ?? '');
            if ($lang === $slug || strcasecmp($lang, $locale) === 0) {
                return $locale;
            }
        }
        return null;
    }

    /**
     * The URL-style slug for a locale ('' when unknown).
     *
     * @param list<array{slug: string, locale: string}> $languages active languages
     */
    public static function slugFor(array $languages, string $locale): string
    {
        foreach ($languages as $language) {
            if (strcasecmp($locale, (string) ($language['locale'] ?? '')) === 0) {
                return (string) ($language['slug'] ?? '');
            }
        }
        return '';
    }
}
