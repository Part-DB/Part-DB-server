<?php

declare(strict_types=1);

namespace App\Services\InfoProviderSystem;

/**
 * Error messages of HTTP requests contain the full URL, and several providers pass their API keys in it.
 * Therefore such messages must be redacted, before they are shown to users.
 */
final class ProviderErrorMessage
{
    public static function fromException(\Throwable $exception): string
    {
        return self::redact($exception->getMessage());
    }

    /**
     * Removes the credentials, query and fragment from all URLs contained in the given message.
     */
    public static function redact(string $message): string
    {
        //Remove credentials in front of the host
        $message = preg_replace('#(https?://)[^/\s"?\#]*@#i', '$1', $message) ?? '';

        //Remove query and fragment
        return preg_replace('#(https?://[^\s"?\#]*)[?\#][^\s"]*#i', '$1?…', $message) ?? '';
    }
}
