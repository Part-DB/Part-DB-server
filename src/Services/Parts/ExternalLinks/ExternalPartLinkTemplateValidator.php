<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Services\Parts\ExternalLinks;

/**
 * Validates an external part link URL template (the "source" of a source_type=template link
 * definition), independently of any concrete part's placeholder values.
 *
 * This is the single source of truth for what makes a template acceptable, shared between the
 * admin settings form ({@see \App\Form\Settings\ExternalPartLinkRulesCollectionType}) and the
 * settings API, so both accept and reject the exact same values.
 */
final class ExternalPartLinkTemplateValidator
{
    /** @var string[] The only placeholders a URL template may use. Kept in sync with ExternalPartLinkResolver. */
    public const ALLOWED_PLACEHOLDERS = ['mpn', 'manufacturer', 'ipn', 'name', 'category', 'footprint', 'id'];

    /**
     * @var string[] URL schemes which are never allowed, even if an administrator lists them as additional schemes,
     * as they can run code in the browser or access local files.
     */
    public const FORBIDDEN_URL_SCHEMES = ['javascript', 'vbscript', 'data', 'file', 'blob', 'filesystem', 'about'];

    /** The syntax of a URL scheme (RFC 3986, section 3.1) */
    private const URL_SCHEME_PATTERN = '[a-zA-Z][a-zA-Z0-9+.\-]*';

    /**
     * Returns the unknown placeholder name if $template uses one, or null if all placeholders
     * (if any) are allowed.
     */
    public static function findUnknownPlaceholder(string $template): ?string
    {
        if (preg_match_all('/\{([^}]+)}/', $template, $matches) > 0) {
            foreach (array_unique($matches[1]) as $placeholder) {
                if (!in_array($placeholder, self::ALLOWED_PLACEHOLDERS, true)) {
                    return $placeholder;
                }
            }
        }

        return null;
    }

    /**
     * Substitutes every placeholder in $template with a harmless sample value and checks that the
     * result is an allowed URL (see isAllowedUrl()). This only validates the template's static skeleton
     * (the parts outside of placeholders) - it cannot know a real part's values.
     * @param  string[]  $additionalSchemes The URL schemes allowed besides http and https (see parseUrlSchemes())
     */
    public static function resolvesToAllowedUrlWithSampleValues(string $template, array $additionalSchemes = []): bool
    {
        $sample = preg_replace_callback(
            '/\{([^}]+)}/',
            static fn (array $m): string => rawurlencode('sample-' . $m[1]),
            $template
        );

        return self::isAllowedUrl($sample, $additionalSchemes);
    }

    /**
     * Checks whether $url may be used as the target of an external link: a well-formed http or https URL, or a URL
     * with one of the additional schemes (e.g. to open an article in an ERP system, which registered its own scheme).
     * Relative URLs, URLs containing whitespace or control characters, and the FORBIDDEN_URL_SCHEMES are rejected.
     * @param  string[]  $additionalSchemes The URL schemes allowed besides http and https (see parseUrlSchemes())
     */
    public static function isAllowedUrl(string $url, array $additionalSchemes = []): bool
    {
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }

        //Browsers ignore whitespace and control characters in a scheme, so they could hide a forbidden scheme
        if (preg_match('/^(' . self::URL_SCHEME_PATTERN . '):[^\x00-\x20\x7F]+$/D', $url, $matches) !== 1) {
            return false;
        }

        $scheme = strtolower($matches[1]);

        return in_array($scheme, $additionalSchemes, true) && !in_array($scheme, self::FORBIDDEN_URL_SCHEMES, true);
    }

    /**
     * Parses a comma separated list of URL schemes (as entered by an administrator) into the lowercase schemes,
     * which may be allowed besides http and https. Invalid and forbidden schemes are left out.
     * @return string[]
     */
    public static function parseUrlSchemes(?string $schemes): array
    {
        $result = [];
        foreach (explode(',', (string) $schemes) as $scheme) {
            $scheme = strtolower(trim($scheme));
            if (preg_match('/^' . self::URL_SCHEME_PATTERN . '$/D', $scheme) === 1
                && !in_array($scheme, self::FORBIDDEN_URL_SCHEMES, true)
                && !in_array($scheme, ['http', 'https'], true)) {
                $result[] = $scheme;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Returns the entries of a comma separated list of URL schemes, which are not valid scheme names or which are
     * forbidden (see FORBIDDEN_URL_SCHEMES).
     * @return string[]
     */
    public static function findInvalidUrlSchemes(?string $schemes): array
    {
        $invalid = [];
        foreach (explode(',', (string) $schemes) as $scheme) {
            $scheme = trim($scheme);
            if ($scheme === '') {
                continue;
            }
            if (preg_match('/^' . self::URL_SCHEME_PATTERN . '$/D', $scheme) !== 1
                || in_array(strtolower($scheme), self::FORBIDDEN_URL_SCHEMES, true)) {
                $invalid[] = $scheme;
            }
        }

        return $invalid;
    }

    /**
     * Convenience combined check used by callers that only need a yes/no answer (e.g. the API's
     * validation callback). Returns null if $template is fine, or one of 'unknown_placeholder' /
     * 'invalid_template' identifying which check failed.
     * @param  string[]  $additionalSchemes The URL schemes allowed besides http and https (see parseUrlSchemes())
     */
    public static function validate(string $template, array $additionalSchemes = []): ?string
    {
        if (self::findUnknownPlaceholder($template) !== null) {
            return 'unknown_placeholder';
        }

        if (!self::resolvesToAllowedUrlWithSampleValues($template, $additionalSchemes)) {
            return 'invalid_template';
        }

        return null;
    }
}
