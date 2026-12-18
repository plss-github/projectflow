<?php

namespace GlpiPlugin\Projectflow;

final class Json
{
    /**
     * JSON body of the AJAX responses.
     *
     * <, >, &, ' and " are written as \u00XX escapes, so the output stays inert even if a browser
     * renders it as HTML; JSON.parse() returns exactly the same values.
     *
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function encode(mixed $data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }
}
