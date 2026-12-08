<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Security;

use Koh\SyliusPoppy\Poppy\Settings;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Applies a joined browser's scopes to the website (Poppy 1.0, section 6):
 * reading needs the read scope, changing anything the write scope, as on the
 * Shop API. The refusal names the missing scope, so the Personal Agent can
 * request it. Off with `web.unscoped`.
 *
 * Runs after the firewall, so the token it reads is the one the
 * authenticator has just confirmed for this request.
 */
final readonly class BrowserScopeListener
{
    public function __construct(private TokenStorageInterface $tokens, private Settings $settings)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokens->getToken();
        $request = $event->getRequest();
        if ($token instanceof PoppyBrowserToken && !BrowserSessionAuthenticator::allows($request, $token, $this->settings)) {
            $missing = $request->isMethodSafe() ? $this->settings->readScope : $this->settings->writeScope;
            $event->setResponse(new Response('This Personal Agent was not given this access. Missing scope: '.$missing, Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=utf-8']));
        }
    }
}
