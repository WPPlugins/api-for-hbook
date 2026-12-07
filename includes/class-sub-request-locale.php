<?php
/**
 * Sub-request locale override (multilingual support).
 *
 * The booking handler hardcodes get_locale() into resa.lang — which selects
 * the language of its emails — and into its localized strings; the loopback
 * sub-request carries the approved booking language in 'hbook-ai-locale' and
 * a `locale` filter swaps it in. This class owns that decision, isolated from
 * WordPress so it can be unit-tested:
 *
 *   - scope: the override only applies to the loopback create sub-request
 *     (POST action=hb_create_resa — LoopbackAdapter is the only producer of
 *     the parameter). Any other request carrying 'hbook-ai-locale' — a plain
 *     front-end hit with ?hbook-ai-locale=... — triggers no resolution work;
 *   - whitelist: the requested value must name an active language;
 *   - re-entrancy: resolution runs behind a guard, because
 *     HBookBridge::getLanguages() falls back to get_locale() when no
 *     multilingual plugin is active — and get_locale() re-applies the
 *     'locale' filter on every call. Un-guarded, the filter would recurse
 *     into itself until PHP exhausts the stack (the request then fatals or
 *     times out). Nested get_locale() calls return the unfiltered locale,
 *     which is what the language list must be built from anyway;
 *   - memo: the override is resolved once per request — get_locale() is
 *     called often, the active languages do not change mid-request.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class SubRequestLocale
{
    /** @var \Closure(string): ?string */
    private \Closure $resolver;

    private bool $resolving = false;
    private bool $resolved = false;
    private ?string $override = null;

    /**
     * @param callable(string): ?string $resolver maps a requested slug or
     *        locale to an active language's locale, or null when the
     *        language is not active (HBookBridge::resolveLocale)
     */
    public function __construct(callable $resolver)
    {
        $this->resolver = \Closure::fromCallable($resolver);
    }

    /**
     * Body of the `locale` filter.
     *
     * @param string $locale the locale WordPress resolved so far
     * @param string $requested raw 'hbook-ai-locale' request value
     * @param bool $loopbackCreate whether this is the loopback create
     *        sub-request (POST action=hb_create_resa)
     */
    public function filter(string $locale, string $requested, bool $loopbackCreate): string
    {
        if (!$loopbackCreate || $requested === '') {
            return $locale;
        }
        // \A...\z, not ^...$: PCRE's $ also matches before a trailing
        // newline, which would let "fr_FR\n" slip past this gate.
        if (!preg_match('/\A[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8})*\z/', $requested)) {
            return $locale;
        }
        if ($this->resolving) {
            // Re-entrant get_locale() while resolving: no override here —
            // resolution itself must see the unfiltered locale.
            return $locale;
        }
        if (!$this->resolved) {
            $this->resolved = true;
            $this->resolving = true;
            try {
                $this->override = ($this->resolver)($requested);
            } finally {
                $this->resolving = false;
            }
        }
        return $this->override ?? $locale;
    }
}
