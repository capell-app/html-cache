<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\HtmlCache\Actions\ResolveHtmlCachePageUrlAction;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/**
 * Page types a package declares show nothing that belongs to one visitor.
 *
 * A signed-out visitor who already has a session normally gets a private render, because a
 * session can hold a flash message, a validation error or a basket. A page of a declared type
 * shows none of that, so such a visitor is served the stored copy when there is one. Their own
 * render is never stored: the layout around the page may still print something from the session.
 * The page is found by its type, not its address: site owners choose and translate the address.
 *
 * Declare a type only when its own output is the same for everyone. Private paths, bypass
 * rules, signed-in visitors, flashed data and unsafe HTML are still handled as on any page.
 */
final class AnonymousSessionPages
{
    private const string MATCH_ATTRIBUTE = 'capell.html_cache.anonymous_session_page';

    /** @var array<string, true> */
    private array $pageTypes = [];

    /** @var array<string, true> */
    private array $privateCookies = [];

    /**
     * @param  string  $blueprintKey  the key of a page type whose output is the same for every visitor
     *
     * @throws InvalidArgumentException when the key is one of Core's general page types, whose content the site owner chooses
     */
    public function declarePageType(string $blueprintKey): void
    {
        throw_if(
            $blueprintKey === '' || PageTypeEnum::tryFrom($blueprintKey) instanceof PageTypeEnum,
            InvalidArgumentException::class,
            sprintf('The page type "%s" cannot be declared the same for every visitor: only a page type whose whole output your package controls can be.', $blueprintKey),
        );

        $this->pageTypes[$blueprintKey] = true;
    }

    /**
     * Keep a visitor carrying this cookie on a private render, for a cookie that changes what any page shows them.
     */
    public function keepPrivateWithCookie(string $cookieName): void
    {
        $this->privateCookies[$cookieName] = true;
    }

    public function matches(Request $request): bool
    {
        if ($this->pageTypes === [] || (! $request->isMethod('GET') && ! $request->isMethod('HEAD'))) {
            return false;
        }

        if (array_any(array_keys($this->privateCookies), static fn (string $cookieName): bool => $request->cookies->has($cookieName))) {
            return false;
        }

        $matched = $request->attributes->get(self::MATCH_ATTRIBUTE);

        if (! is_bool($matched)) {
            $matched = $this->isDeclaredPage($request);
            $request->attributes->set(self::MATCH_ATTRIBUTE, $matched);
        }

        return $matched;
    }

    private function isDeclaredPage(Request $request): bool
    {
        try {
            // Without events, so these lookups are not recorded as models the page rendered.
            return PageUrl::withoutEvents(function () use ($request): bool {
                $pageUrl = ResolveHtmlCachePageUrlAction::run($request);

                // An alias or redirect has a type; only the page's own address has none.
                if (! $pageUrl instanceof PageUrl || $pageUrl->type !== null) {
                    return false;
                }

                // Only a page has a declared type. The class of another record may be gone with its extension.
                if ($pageUrl->pageable_type !== (new Page)->getMorphClass()) {
                    return false;
                }

                $page = $pageUrl->pageable;
                $key = $page instanceof Page ? $page->blueprint?->key : null;

                return is_string($key) && isset($this->pageTypes[$key]);
            });
        } catch (Throwable $throwable) {
            // Unknown means private, as it is for every page that declares nothing.
            report($throwable);

            return false;
        }
    }
}
