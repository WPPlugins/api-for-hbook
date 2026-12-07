<?php
/**
 * Language presentation for GET /languages (discovery for the `lang`
 * parameter).
 *
 * Pure PHP (WordPress-free). Clients cannot pass a `lang` value without
 * knowing the site's active languages first — this maps HBookBridge's
 * getLanguages() rows onto a stable shape documenting the `lang` vocabulary
 * (slugs and locales both resolve; see LanguageResolver).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class LanguagePresenter
{
    /**
     * @param list<array{slug: string, locale: string, name: string, default: bool}> $languages
     *     active languages (HBookBridge::getLanguages() shape)
     * @return array{
     *     default: string,
     *     languages: list<array{slug: string, locale: string, name: string, default: bool}>,
     *     notes: array<string, string>
     * }
     */
    public static function describe(array $languages): array
    {
        $presented = [];
        $default = '';
        foreach ($languages as $language) {
            $slug = (string) ($language['slug'] ?? '');
            $isDefault = !empty($language['default']);
            if ($isDefault && $default === '') {
                $default = $slug;
            }
            $presented[] = [
                'slug' => $slug,
                'locale' => (string) ($language['locale'] ?? ''),
                'name' => (string) ($language['name'] ?? ''),
                'default' => $isDefault,
            ];
        }
        if ($default === '' && $presented !== []) {
            $default = (string) $presented[0]['slug'];
        }
        return [
            'default' => $default,
            'languages' => $presented,
            'notes' => [
                'lang_parameter' => 'Accepts a language slug (e.g. fr) or locale (e.g. fr_FR); '
                    . 'requests without lang use the default language.',
                'fallback' => 'Untranslated text falls back to the default language '
                    . 'with language_fallback: true.',
            ],
        ];
    }
}
