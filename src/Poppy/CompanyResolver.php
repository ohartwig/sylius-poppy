<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Poppy;

use Koh\Poppy\Client\ClientPolicy;
use Koh\Poppy\Discovery\Api;
use Koh\Poppy\Discovery\PoppyDocument;
use Koh\Poppy\Discovery\Scope;
use Koh\Poppy\Dpop\NonceSource;
use Koh\Poppy\Http\JsonFetcher;
use Koh\Poppy\Http\Url;
use Koh\Poppy\PoppyServer;
use Koh\Poppy\Replay\ReplayGuard;
use Koh\Poppy\Server\Endpoints;
use Koh\Poppy\Server\RateLimiter;
use Koh\Poppy\Server\Scopes;
use Koh\Poppy\Server\ServerConfiguration;
use Koh\Poppy\Server\Storage\PoppyStorage;
use Koh\Poppy\Tasks\Alternative;
use Koh\Poppy\Tasks\TaskCoverage;
use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds the Company for the current request's channel (Poppy 1.0).
 *
 * The configuration follows from what is installed and enabled, never the
 * other way round: no server, no `auth`; no Shop API wiring, no `apis`; no
 * sign-in, `auth.disabled`. With browser join and sign-in on, the shop
 * supports `poppy:browser-sign-in` (section 6): the website applies the
 * Shop API's read and write scopes to a joined browser, so the scope adds
 * nothing beyond them — unless `web.unscoped` says the website gives the
 * account's full access, and the scope is described that way. A host that does not resolve to an HTTPS URL —
 * a bare IP, a preview hostname without TLS — gets the website-only document,
 * because an issuer has to be an HTTPS URL and would be wrong on any other
 * host.
 */
final class CompanyResolver
{
    public const ISSUER_PATH = '/poppy';

    /** @var array<string, PoppyServer> one server per issuer and process */
    private array $servers = [];

    public function __construct(
        private readonly AgentContextFactoryInterface $contexts,
        private readonly Settings $settings,
        private readonly PoppyStorage $storage,
        private readonly ReplayGuard $replayGuard,
        private readonly ClientPolicy $policy,
        private readonly JsonFetcher $fetcher,
        private readonly ClockInterface $clock,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly RateLimiter $rateLimiter,
        private readonly ?NonceSource $nonces = null,
    ) {}

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function resolve(): Company
    {
        $context = $this->contexts->create();
        $domain = (string) Url::host($context->baseUrl);
        $name = $this->settings->organizationName ?? $context->channel->getName() ?? $domain;

        $issuer = $this->settings->issuer ?? $context->baseUrl.self::ISSUER_PATH;
        if (!$this->settings->server || '' === $domain || !Url::isHttps($issuer)) {
            return new Company($context, new PoppyDocument($name, $domain), null, $domain, null, null, null, null, null);
        }

        $apis = [];
        if ($this->settings->shopApi) {
            $apis[] = Api::openApi($context->url($this->settings->shopApiOpenApiPath), $this->settings->shopApiDescription);
        }

        $domains = null !== $this->settings->issuer && [] !== $this->settings->domains ? $this->settings->domains : [$domain];
        if (!\in_array($domain, array_map('strtolower', $domains), true)) {
            // A channel the fixed issuer does not list cannot name it: the
            // issuer's protected_resources would contradict the document.
            return new Company($context, new PoppyDocument($name, $domain), null, $domain, null, null, null, null, null);
        }

        $signIn = $this->settings->directSignIn || $this->settings->deviceSignIn;
        // web.disabled needs an API to point agents to instead (section 6); without one it is ignored.
        $webDisabled = $this->settings->webDisabled && $this->settings->shopApi;
        $browserJoin = $this->settings->browserSession && !$webDisabled;
        $scopes = $this->settings->scopes;
        if ($browserJoin && $signIn && !\in_array(Scopes::BROWSER_SIGN_IN, array_map(static fn (Scope $scope): string => $scope->name, $scopes), true)) {
            $scopes[] = $this->settings->webUnscoped
                ? new Scope(Scopes::BROWSER_SIGN_IN, 'Browse the shop website signed in, and see and do anything your account can do there.', Scope::CHANGES_IRREVERSIBLE, true)
                : new Scope(Scopes::BROWSER_SIGN_IN, 'Use the shop website signed in, with the other access you approve. Adds nothing beyond them.');
        }

        $configuration = new ServerConfiguration(
            $issuer,
            $domains,
            Endpoints::below($issuer),
            $scopes,
            directSignIn: $this->settings->directSignIn,
            deviceSignIn: $this->settings->deviceSignIn,
            deviceScopes: $this->settings->deviceScopes,
            apis: $apis,
            accessTokenTtl: $this->settings->accessTokenTtl,
            sessionLifetime: $this->settings->sessionLifetime,
            refreshTokenTtl: $this->settings->refreshTokenTtl > 0 ? $this->settings->refreshTokenTtl : null,
        );

        $server = $this->servers[$issuer] ??= new PoppyServer(
            $configuration,
            $this->storage,
            $this->replayGuard,
            $this->policy,
            $this->fetcher,
            $this->clock,
            $this->responseFactory,
            $this->streamFactory,
            $this->rateLimiter,
            $this->settings->dpopNonces ? $this->nonces : null,
        );

        $browserSession = $browserJoin ? $context->url(self::ISSUER_PATH.'/browser-session') : null;
        $feedback = $this->settings->feedback ? $context->url(self::ISSUER_PATH.'/feedback') : null;
        $excluded = array_map(static fn (?string $instead): ?Alternative => null !== $instead ? new Alternative($instead) : null, $this->settings->excludedTasks);
        $coverage = null !== $feedback || [] !== $excluded ? new TaskCoverage($excluded, $feedback, $apis) : null;
        $tasks = null !== $coverage ? $context->url(self::ISSUER_PATH.'/tasks') : null;

        return new Company(
            $context,
            new PoppyDocument(
                $name,
                $domain,
                $configuration,
                $apis,
                web: !$webDisabled,
                browserSessionEndpoint: $browserSession,
                tasksEndpoint: $tasks,
                webDisabled: $webDisabled,
                webUnscoped: $this->settings->webUnscoped && null !== $browserSession,
            ),
            $server,
            $domain,
            $browserSession,
            $feedback,
            $this->settings->shopApi ? $this->settings->shopApiPrefix : null,
            $tasks,
            $coverage,
        );
    }
}
