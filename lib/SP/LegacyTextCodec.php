<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

declare(strict_types=1);

namespace SP;

/**
 * Compatibility with existing inputs, persisted LDAP filters and event text.
 * These strings still need context-specific escaping when rendered.
 */
final class LegacyTextCodec
{
    private const FLAGS = ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML401;

    public static function encodeInput(string $text): string
    {
        return htmlspecialchars($text, self::FLAGS);
    }

    public static function encodeLdapFilter(?string $filter): ?string
    {
        // Existing XML files and config caches store one layer of encoding.
        return $filter === null ? null : htmlspecialchars($filter, self::FLAGS, 'UTF-8');
    }

    public static function decodeLdapFilter(string $filter): string
    {
        return htmlspecialchars_decode($filter, ENT_NOQUOTES);
    }

    public static function removeTags(string $text): string
    {
        // Preserve whitespace and adjacent text, including in URLs.
        return strip_tags($text);
    }
}
