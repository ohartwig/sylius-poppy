<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Routing;

use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusPoppy\Poppy\Settings;

/**
 * Which shop pages have protected resource metadata of their own at their
 * RFC 9728 §3.1 path: the locale roots of the current channel, `/de_DE/`
 * described at `/.well-known/oauth-protected-resource/de_DE/`.
 *
 * A client that knows a page URL inserts its path after the well-known prefix
 * and does not fall back to the bare document, so a shop whose home page
 * redirects to `/{locale}/` has to answer there too. The shop website is the
 * same protected resource as the domain: a Personal Agent signs in to it with
 * the Company's issuer (browser join, Poppy 1.0 section 6).
 *
 * Used as a route condition (routing.condition_service), not as a 404 in the
 * controller, because Symfony stops at the first matching route: any other
 * path, `_mcp` above all, must fall through to the route that describes it.
 */
final readonly class PageResourceCondition
{
    public const ALIAS = 'koh_poppy_page_resource';

    /** Sylius' own `_locale` requirement, plus the trailing slash of the locale root. */
    public const REQUIREMENT = '[A-Za-z]{2,4}(?:_(?:[A-Za-z]{4}|[0-9]{3}))?(?:_(?:[A-Za-z]{2}|[0-9]{3}))?/?';

    public function __construct(
        private AgentContextFactoryInterface $contexts,
        private Settings $settings,
    ) {}

    public function serves(string $page): bool
    {
        if (!$this->settings->enabled || 1 !== preg_match('#\A'.self::REQUIREMENT.'\z#', $page)) {
            return false;
        }

        $context = $this->contexts->create();
        $locales = [] !== $context->localeCodes ? $context->localeCodes : [$context->localeCode];

        return \in_array(rtrim($page, '/'), $locales, true);
    }
}
