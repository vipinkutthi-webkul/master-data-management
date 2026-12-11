<?php

namespace Webkul\MasterDataManagement\Support;

/**
 * Text printed into a page that Vue compiles, where the markup around it cannot carry `v-pre`.
 */
class VueText
{
    /**
     * The same text to the eye, with a zero-width space between braces so Vue reads no expression in it.
     */
    public static function inert(string $text): string
    {
        return preg_replace('/\{(?=\{)/', "{\u{200B}", $text);
    }
}
