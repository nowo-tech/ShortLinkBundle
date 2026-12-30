<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Settings;

use Closure;
use Nowo\ShortLinkBundle\Domain\TranslationDomain;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Help text of a settings field with the configured value that an empty field keeps. The value is asked for when the text
 * is printed, not when the field is declared: Instance Settings declares the fields of every section also while the cache
 * is warmed up and when a value of another section is read. A value that cannot be resolved there (an environment
 * variable that exists only on the command line) or used is left out of the text, and so is the reason.
 *
 * Only for a value that everybody who opens the settings page may read: never a secret, nor a URL that can hold one.
 */
final readonly class ConfiguredValueHelp implements TranslatableInterface
{
    /**
     * @param string $key translation key with `%configured%`; `<key>_keep` is the text for null, `<key>_unknown` the one without the value
     * @param Closure(): (int|string|null) $configured asks for the configured value; throws when there is none that can be used
     */
    public function __construct(private string $key, private Closure $configured)
    {
    }

    /**
     * The text, with the value when it can be used.
     */
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        try {
            $configured = ($this->configured)();
        } catch (Throwable) {
            return $translator->trans($this->key . '_unknown', [], TranslationDomain::NAME, $locale);
        }

        return $configured === null
            ? $translator->trans($this->key . '_keep', [], TranslationDomain::NAME, $locale)
            : $translator->trans($this->key, ['%configured%' => (string) $configured], TranslationDomain::NAME, $locale);
    }
}
