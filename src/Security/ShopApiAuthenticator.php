<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Security;

use Koh\Poppy\Exception\PoppyError;
use Koh\Poppy\Resource\SessionContext;
use Koh\Poppy\Session\SessionJwtVerifier;
use Koh\SyliusPoppy\Http\PsrBridge;
use Koh\SyliusPoppy\Poppy\CompanyResolver;
use Koh\SyliusPoppy\Poppy\Settings;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\User\Repository\UserRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Poppy requests on the Sylius Shop API (Poppy 1.0, section 7).
 *
 * Every Poppy request carries the Session header; a signed-in one also an
 * access token. The Session header is verified on every such request, so the
 * Session is known even to a guest. A signed-in request authenticates as the
 * customer within its scopes: the configured read scope to read, the write
 * scope to change anything. A signed-out request authenticates nobody — it
 * goes on as a guest, which is what the Shop API offers guests (catalogue,
 * guest cart, checkout), and the Session is left on the request for whatever
 * wants to know which agent asked. Anything that fails verification is
 * refused as section 7 prescribes: token errors in `WWW-Authenticate`,
 * `invalid_session`, `session_ended` and `version_unsupported` as JSON.
 *
 * Requests without the Session header are not looked at, so the Shop API's
 * own JWT login keeps working.
 *
 * Register it on the api_shop firewall, see the README.
 */
final class ShopApiAuthenticator extends AbstractAuthenticator
{
    public const SESSION_ATTRIBUTE = '_poppy_session';

    /** @param UserRepositoryInterface<ShopUserInterface> $users */
    public function __construct(
        private readonly CompanyResolver $companies,
        private readonly PsrBridge $bridge,
        private readonly UserRepositoryInterface $users,
        private readonly Settings $settings,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->headers->has(SessionJwtVerifier::HEADER);
    }

    public function authenticate(Request $request): Passport
    {
        $company = $this->companies->resolve();
        if (null === $company->server || null === $company->shopApiPrefix || !str_starts_with($request->getPathInfo(), $company->shopApiPrefix)) {
            throw new PoppyAuthenticationException(PoppyError::invalidSession('Poppy requests are not accepted here.'));
        }

        try {
            $session = $company->server->resourceGuard()->authenticate($this->bridge->request($request), $company->url($request->getPathInfo()));
            $request->attributes->set(self::SESSION_ATTRIBUTE, $session);
            $accountId = $this->requiredAccount($request, $session);
        } catch (PoppyError $error) {
            throw new PoppyAuthenticationException($error);
        }

        if (null === $accountId) {
            throw new SignedOutSession();
        }

        $user = ctype_digit($accountId) ? $this->users->find((int) $accountId) : null;
        if (!$user instanceof ShopUserInterface || !$user->isEnabled()) {
            throw new PoppyAuthenticationException(PoppyError::invalidToken('The account no longer exists.'));
        }

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn (): ShopUserInterface => $user));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if ($exception instanceof SignedOutSession) {
            return null;
        }

        $error = $exception instanceof PoppyAuthenticationException ? $exception->error : PoppyError::invalidToken();
        $server = $this->companies->resolve()->server;
        if (null === $server) {
            return new JsonResponse($error->body(), $error->status, ['Cache-Control' => 'no-store'] + $error->headers);
        }

        return $this->bridge->response($server->resourceErrors()->response($error));
    }

    /**
     * The account a signed-in request acts for, after the scope check; null
     * for a signed-out Session.
     *
     * @throws PoppyError insufficient_scope
     */
    private function requiredAccount(Request $request, SessionContext $session): ?string
    {
        if (!$session->isSignedIn()) {
            return null;
        }

        return $session->requireScopes($request->isMethodSafe() ? $this->settings->readScope : $this->settings->writeScope);
    }
}
