<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Security;

use Koh\Poppy\Server\BrowserCookie;
use Koh\SyliusPoppy\Controller\BrowserSessionController;
use Koh\SyliusPoppy\Poppy\CompanyResolver;
use Koh\SyliusPoppy\Poppy\Settings;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\User\Repository\UserRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * The shop firewall's view of a Personal Agent's browser (Poppy 1.0,
 * section 6).
 *
 * After a signed-in join, the shop handles the browser as the account the
 * join authorized, with its scopes, whatever other login the browser holds,
 * until the sign-in ends: then the browser is signed out, and an earlier
 * login does not come back. A signed-out join leaves the browser's own login
 * alone. So this authenticator runs when the cookie names a signed-in join
 * that is not yet the current token, and when a token it created is current
 * but no longer backed by a signed-in join, to remove it. A failure never
 * shows an error.
 *
 * Unless `web.unscoped` is set, the website applies the Shop API's scopes:
 * reading needs the read scope, changing anything the write scope
 * (BrowserScopeListener).
 *
 * Register it on the shop firewall, see the README.
 */
final class BrowserSessionAuthenticator extends AbstractAuthenticator
{
    /** @param UserRepositoryInterface<ShopUserInterface> $users */
    public function __construct(
        private readonly CompanyResolver $companies,
        private readonly BrowserCookie $cookie,
        private readonly UserRepositoryInterface $users,
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function supports(Request $request): bool
    {
        $current = $this->tokens->getToken();
        $state = $request->cookies->has(BrowserSessionController::COOKIE) ? $this->state($request) : null;
        if (null === $state) {
            // No signed-in join: remove our own token if one is left, never another login.
            return $current instanceof PoppyBrowserToken;
        }

        return !$current instanceof PoppyBrowserToken
            || $state[0] !== $current->getSessionId() || $state[1] !== $current->getUserIdentifier() || $state[2] !== $current->getScopes();
    }

    public function authenticate(Request $request): Passport
    {
        $state = $request->cookies->has(BrowserSessionController::COOKIE) ? $this->state($request) : null;
        if (null === $state) {
            throw new CustomUserMessageAuthenticationException('No signed-in browser join.');
        }
        [$joinId, $identifier, $scopes, $user] = $state;

        $passport = new SelfValidatingPassport(new UserBadge($identifier, static fn (): ShopUserInterface => $user));
        $passport->setAttribute('poppy_session', $joinId);
        $passport->setAttribute('poppy_scopes', $scopes);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $joinId = $passport->getAttribute('poppy_session');
        $scopes = $passport->getAttribute('poppy_scopes');

        return new PoppyBrowserToken(
            $user,
            $firewallName,
            array_values($user->getRoles()),
            \is_string($joinId) ? $joinId : '',
            \is_array($scopes) ? array_values(array_filter($scopes, 'is_string')) : [],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // The join's sign-in ended: the browser is signed out, and the login
        // it had before the join does not come back (section 6).
        if ($this->tokens->getToken() instanceof PoppyBrowserToken) {
            $this->tokens->setToken(null);
        }

        return null;
    }

    /**
     * The join behind the cookie, if it is signed in to an account that is an
     * enabled shop user.
     *
     * @return array{string, string, list<string>, ShopUserInterface}|null
     */
    private function state(Request $request): ?array
    {
        $value = $request->cookies->get(BrowserSessionController::COOKIE);
        $joinId = \is_string($value) ? $this->cookie->sessionId($value) : null;
        $company = null !== $joinId ? $this->companies->resolve() : null;
        $server = $company?->server;
        if (null === $joinId || null === $server || null === $company->browserSessionEndpoint) {
            return null;
        }

        $joined = $server->browserSessions($company->browserSessionEndpoint)->current($joinId);
        $accountId = $joined?->accountId;
        if (null === $joined || null === $accountId || !ctype_digit($accountId)) {
            return null;
        }

        $user = $this->users->find((int) $accountId);
        if (!$user instanceof ShopUserInterface || !$user->isEnabled()) {
            return null;
        }

        return [$joined->joinId, $user->getUserIdentifier(), $joined->scopes, $user];
    }

    /** Whether the request may go on under the join's scopes. */
    public static function allows(Request $request, PoppyBrowserToken $token, Settings $settings): bool
    {
        if ($settings->webUnscoped) {
            return true;
        }

        return \in_array($request->isMethodSafe() ? $settings->readScope : $settings->writeScope, $token->getScopes(), true);
    }
}
