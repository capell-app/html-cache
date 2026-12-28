<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

/**
 * Tells whether HTML holds a Livewire component and nothing that starts it.
 *
 * Livewire adds its script to such a page by itself, but only when the request has been handled, after the
 * page cache took its copy. The first visitor then has a working form and everyone after them a dead one, so
 * a page in this state is never stored, and a copy stored in it is made again.
 */
final class LivewireRuntimeInspector
{
    public static function isMissingFrom(string $html): bool
    {
        return str_contains($html, 'wire:snapshot')
            && preg_match('#<[a-z](?:[^<>"\']|"[^"]*+"|\'[^\']*+\')*?\swire:snapshot\s*=#i', $html) !== 0
            && preg_match('#<script\b[^>]*\bdata-update-uri\s*=#i', $html) !== 1
            && preg_match('#<script\b[^>]*>\s*window\.livewireScriptConfig\s*=#i', $html) !== 1;
    }
}
