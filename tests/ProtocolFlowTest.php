<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Tests;

use Koh\Poppy\Jose\Base64Url;
use Koh\Poppy\Resource\SessionContext;
use Koh\Poppy\Server\BrowserCookie;
use Koh\SyliusPoppy\Controller\BrowserSessionController;
use Koh\SyliusPoppy\Controller\EndpointController;
use Koh\SyliusPoppy\Controller\ShopPages;
use Koh\SyliusPoppy\Http\PsrBridge;
use Koh\SyliusPoppy\Security\BrowserSessionAuthenticator;
use Koh\SyliusPoppy\Security\PoppyAuthenticationException;
use Koh\SyliusPoppy\Security\PoppyBrowserToken;
use Koh\SyliusPoppy\Security\ShopApiAuthenticator;
use Koh\SyliusPoppy\Security\SignedOutSession;
use Koh\SyliusPoppy\Tests\Support\PersonalAgent;
use Koh\SyliusPoppy\Tests\Support\ShopKit;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Locale\Context\LocaleContextInterface;
use Sylius\Component\User\Repository\UserRepositoryInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Twig\Environment;

/**
 * Poppy 1.0 through the Symfony layer: token requests as HttpFoundation
 * requests, Session headers and access tokens on the Shop API, and a browser
 * joining the Session with a one-time code and being signed in and out with it.
 */
final class ProtocolFlowTest extends TestCase
{
    private ShopKit $kit;

    private PersonalAgent $agent;

    private EndpointController $endpoints;

    protected function setUp(): void
    {
        $channel = $this->createStub(ChannelInterface::class);
        $channel->method('getName')->willReturn('Example Shop');
        $this->kit = new ShopKit($channel);
        $this->agent = new PersonalAgent();
        $this->agent->publish($this->kit->http);
        $this->endpoints = new EndpointController($this->kit->companies, new PsrBridge(), $this->kit->feedback);
    }

    public function testTheProtectedResourceMetadataNamesTheIssuer(): void
    {
        $metadata = $this->kit->companies->resolve()->server?->protectedResourceMetadata('shop.example');

        self::assertSame('https://shop.example', $metadata['resource'] ?? null);
        self::assertSame([ShopKit::ISSUER], $metadata['authorization_servers'] ?? null);
    }

    public function testAnInvalidTokenRequestAnswersAnOAuthError(): void
    {
        $response = $this->endpoints->token(ShopKit::form('/poppy/token', ['grant_type' => 'password']));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('invalid_client', ShopKit::json($response)['error']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testTheShopApiAcceptsASignedInRequestWithinItsScopes(): void
    {
        $accessToken = ShopKit::text($this->signIn(['account:read']), 'access_token');
        $authenticator = $this->shopApi();

        $read = $this->apiRequest('GET', '/api/v2/shop/orders', $accessToken);
        self::assertTrue($authenticator->supports($read));
        $passport = $authenticator->authenticate($read);
        self::assertInstanceOf(Passport::class, $passport);
        self::assertSame('customer@shop.example', $passport->getUser()->getUserIdentifier());

        $write = $this->apiRequest('POST', '/api/v2/shop/addresses', $accessToken);
        try {
            $authenticator->authenticate($write);
            self::fail('account:read must not write');
        } catch (PoppyAuthenticationException $exception) {
            $response = $authenticator->onAuthenticationFailure($write, $exception);
            self::assertNotNull($response);
            self::assertSame(403, $response->getStatusCode());
            self::assertStringContainsString('insufficient_scope', (string) $response->headers->get('WWW-Authenticate'));
            self::assertStringContainsString('scope="account:write"', (string) $response->headers->get('WWW-Authenticate'));
        }
    }

    public function testASignedOutRequestContinuesAsGuestOnTheShopApi(): void
    {
        $authenticator = $this->shopApi();
        $request = $this->apiRequest('GET', '/api/v2/shop/products');

        self::assertTrue($authenticator->supports($request));
        try {
            $authenticator->authenticate($request);
            self::fail('a signed-out request authenticates nobody');
        } catch (SignedOutSession $exception) {
            self::assertNull($authenticator->onAuthenticationFailure($request, $exception), 'the request goes on as a guest');
            $session = $request->attributes->get(ShopApiAuthenticator::SESSION_ATTRIBUTE);
            self::assertInstanceOf(SessionContext::class, $session);
            self::assertSame(PersonalAgent::USER, $session->userId);
        }
    }

    public function testABrokenSessionHeaderOrProofIsRefused(): void
    {
        $authenticator = $this->shopApi();

        $wrongVersion = $this->apiRequest('GET', '/api/v2/shop/products');
        $wrongVersion->headers->set('Poppy-Version', '0.2');
        $this->assertRefused($authenticator, $wrongVersion, 400, 'version_unsupported');

        $wrongUrl = $this->apiRequest('GET', '/api/v2/shop/products');
        $wrongUrl->headers->set('Poppy-Session', $this->agent->sessionJwt('GET', ShopKit::BASE.'/api/v2/shop/other', ShopKit::ISSUER, $this->kit->clock->now()));
        $this->assertRefused($authenticator, $wrongUrl, 400, 'invalid_session');

        $accessToken = ShopKit::text($this->signIn(['account:read']), 'access_token');
        $badProof = $this->apiRequest('GET', '/api/v2/shop/products', $accessToken);
        $badProof->headers->set('DPoP', $this->agent->dpopProof('GET', ShopKit::BASE.'/api/v2/shop/other', $this->kit->clock->now(), $accessToken));
        $response = $this->assertRefused($authenticator, $badProof, 401, null);
        self::assertStringStartsWith('DPoP error="invalid_dpop_proof"', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function testARequestWithoutTheSessionHeaderIsLeftToTheJwtLogin(): void
    {
        $request = Request::create(ShopKit::BASE.'/api/v2/shop/orders');
        $request->headers->set('Authorization', 'Bearer eyJ.jwt.token');

        self::assertFalse($this->shopApi()->supports($request));
    }

    public function testABrowserJoinsTheSessionAndIsSignedInAndOutWithIt(): void
    {
        $tokens = $this->signIn(['account:read', 'poppy:browser-sign-in']);
        $cookies = new BrowserCookie(str_repeat('c', 32));
        $controller = new BrowserSessionController($this->kit->companies, $cookies, $this->pages(), new PsrBridge());

        // Step 1: the page and the cookie that ties the code to this browser.
        $page = $controller(Request::create(ShopKit::BASE.'/poppy/browser-session'));
        self::assertSame(200, $page->getStatusCode());
        self::assertSame(1, preg_match('/name="code" value="([^"]+)"/', (string) $page->getContent(), $code));
        self::assertSame(1, preg_match('/^__Host-poppy_join=([^;]+);/', (string) $page->headers->get('Set-Cookie'), $binding));

        // Step 2: the agent authorizes the code, signed in.
        $authorize = Request::create(ShopKit::BASE.'/poppy/browser-session/authorize', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['code' => $code[1] ?? ''], \JSON_THROW_ON_ERROR));
        $this->sign($authorize, ShopKit::text($tokens, 'access_token'));
        self::assertSame(204, $this->endpoints->authorizeBrowser($authorize)->getStatusCode());

        // Step 3: the browser submits the form with its cookie.
        $submit = ShopKit::form('/poppy/browser-session', ['code' => $code[1] ?? '']);
        $submit->cookies->set('__Host-poppy_join', $binding[1] ?? '');
        $response = $controller($submit);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame(ShopKit::BASE.'/', $response->headers->get('Location'));
        $cookie = null;
        foreach ($response->headers->getCookies() as $candidate) {
            if (BrowserSessionController::COOKIE === $candidate->getName()) {
                $cookie = $candidate;
            }
        }
        self::assertInstanceOf(Cookie::class, $cookie);
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertStringContainsString('__Host-poppy_join=deleted;', implode("\n", $response->headers->all('set-cookie')), 'the join cookie is cleared');

        // The browser is the customer, within the join's scopes.
        $storage = new TokenStorage();
        $authenticator = new BrowserSessionAuthenticator($this->kit->companies, $cookies, $this->users(), $storage);
        $browse = Request::create(ShopKit::BASE.'/de_DE/account');
        $browse->cookies->set(BrowserSessionController::COOKIE, (string) $cookie->getValue());
        self::assertTrue($authenticator->supports($browse));
        $token = $authenticator->createToken($authenticator->authenticate($browse), 'shop');
        self::assertInstanceOf(PoppyBrowserToken::class, $token);
        self::assertSame(['account:read', 'poppy:browser-sign-in'], $token->getScopes());
        $storage->setToken($token);
        self::assertFalse($authenticator->supports($browse), 'nothing changed, nothing to redo');
        $settings = $this->kit->companies->settings();
        self::assertFalse(BrowserSessionAuthenticator::allows(Request::create(ShopKit::BASE.'/de_DE/account/profile/edit', 'POST'), $token, $settings), 'account:read may not change anything');
        self::assertTrue(BrowserSessionAuthenticator::allows(Request::create(ShopKit::BASE.'/de_DE/account'), $token, $settings));

        // Sign-out: the browser is signed out at once.
        $this->kit->companies->resolve()->server?->disconnector()->disconnect('42', $this->agent->clientId);
        self::assertTrue($authenticator->supports($browse), 'the join no longer signs in');
        try {
            $authenticator->authenticate($browse);
            self::fail('signed out again');
        } catch (AuthenticationException $exception) {
            $authenticator->onAuthenticationFailure($browse, $exception);
            self::assertNull($storage->getToken());
        }
    }

    public function testASignedOutJoinLeavesTheBrowsersOwnLoginAlone(): void
    {
        $storage = new TokenStorage();
        $own = $this->createStub(TokenInterface::class);
        $storage->setToken($own);
        $authenticator = new BrowserSessionAuthenticator($this->kit->companies, new BrowserCookie(str_repeat('c', 32)), $this->users(), $storage);
        $page = Request::create(ShopKit::BASE.'/de_DE/account');
        $page->cookies->set(BrowserSessionController::COOKIE, 'bj_x.forged');

        self::assertFalse($authenticator->supports($page), 'no signed-in join: the shop login stays');
        self::assertSame($own, $storage->getToken());
    }

    public function testAForgedCookieSignsNobodyIn(): void
    {
        $authenticator = new BrowserSessionAuthenticator($this->kit->companies, new BrowserCookie(str_repeat('c', 32)), $this->users(), new TokenStorage());
        $page = Request::create(ShopKit::BASE.'/de_DE/account');
        $page->cookies->set(BrowserSessionController::COOKIE, 'bj_x.forged');

        $this->expectException(AuthenticationException::class);
        $authenticator->authenticate($page);
    }

    public function testTasksAndFeedback(): void
    {
        $tasks = $this->endpoints->tasks(Request::create(ShopKit::BASE.'/poppy/tasks'));
        self::assertSame(['feedback' => ['endpoint' => ShopKit::ISSUER.'/feedback']], ShopKit::json($tasks));

        $request = Request::create(ShopKit::BASE.'/poppy/feedback', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"task":"Gift card","description":"No field for it."}');
        $this->sign($request);

        self::assertSame(202, $this->endpoints->feedback($request)->getStatusCode());
        self::assertSame('Gift card', $this->kit->feedback->latest()[0]['task'] ?? null);
    }

    /**
     * Direct Sign-In for customer 42.
     *
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     */
    private function signIn(array $scopes): array
    {
        $signIn = $this->kit->companies->resolve()->server?->directSignIn();
        self::assertNotNull($signIn);
        $verifier = Base64Url::encode(random_bytes(32));
        $redirect = $signIn->approve($signIn->validate([
            'response_type' => 'code',
            'client_id' => $this->agent->clientId,
            'redirect_uri' => $this->agent->redirectUri,
            'scope' => implode(' ', $scopes),
            'code_challenge' => Base64Url::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'consent',
        ]), '42', $scopes);
        parse_str((string) parse_url($redirect, \PHP_URL_QUERY), $query);

        $now = $this->kit->clock->now();
        $response = $this->endpoints->token(ShopKit::form('/poppy/token', [
            'grant_type' => 'authorization_code',
            'code' => \is_string($query['code'] ?? null) ? $query['code'] : '',
            'redirect_uri' => $this->agent->redirectUri,
            'code_verifier' => $verifier,
        ] + $this->agent->clientAuthentication(ShopKit::ISSUER, $now), $this->agent->dpopProof('POST', ShopKit::ISSUER.'/token', $now)));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return ShopKit::json($response);
    }

    private function apiRequest(string $method, string $path, ?string $accessToken = null): Request
    {
        return $this->sign(Request::create(ShopKit::BASE.$path, $method), $accessToken);
    }

    /** Adds the Session header, Poppy-Version and, signed in, the access token with its DPoP proof. */
    private function sign(Request $request, ?string $accessToken = null): Request
    {
        $url = ShopKit::BASE.$request->getPathInfo();
        $now = $this->kit->clock->now();
        $request->headers->set('Poppy-Session', $this->agent->sessionJwt($request->getMethod(), $url, ShopKit::ISSUER, $now, $accessToken));
        $request->headers->set('Poppy-Version', '1.0');
        if (null !== $accessToken) {
            $request->headers->set('Authorization', 'DPoP '.$accessToken);
            $request->headers->set('DPoP', $this->agent->dpopProof($request->getMethod(), $url, $now, $accessToken));
        }

        return $request;
    }

    private function shopApi(): ShopApiAuthenticator
    {
        return new ShopApiAuthenticator($this->kit->companies, new PsrBridge(), $this->users(), $this->kit->companies->settings());
    }

    private function assertRefused(ShopApiAuthenticator $authenticator, Request $request, int $status, ?string $error): \Symfony\Component\HttpFoundation\Response
    {
        try {
            $authenticator->authenticate($request);
            self::fail('expected a refusal');
        } catch (PoppyAuthenticationException $exception) {
            $response = $authenticator->onAuthenticationFailure($request, $exception);
            self::assertNotNull($response);
            self::assertSame($status, $response->getStatusCode());
            if (null !== $error) {
                self::assertSame($error, ShopKit::json($response)['error'] ?? null);
            }

            return $response;
        }
    }

    /** @return UserRepositoryInterface<ShopUserInterface> */
    private function users(): UserRepositoryInterface
    {
        $user = $this->createStub(ShopUserInterface::class);
        $user->method('getId')->willReturn(42);
        $user->method('isEnabled')->willReturn(true);
        $user->method('getUserIdentifier')->willReturn('customer@shop.example');
        $user->method('getRoles')->willReturn(['ROLE_USER']);

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('find')->willReturnCallback(static fn (mixed $id): ?ShopUserInterface => 42 === $id ? $user : null);

        return $users;
    }

    private function pages(): ShopPages
    {
        return new ShopPages(
            $this->createStub(Security::class),
            $this->createStub(Environment::class),
            $this->createStub(CsrfTokenManagerInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(LocaleContextInterface::class),
        );
    }
}
