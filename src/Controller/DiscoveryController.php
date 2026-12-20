<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Controller;

use Koh\Poppy\Discovery\AuthorizationServerMetadata;
use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusPoppy\Poppy\CompanyResolver;
use Koh\SyliusPoppy\Routing\PageResourceCondition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `/.well-known/poppy.json`, the domain's RFC 9728 protected resource
 * metadata (how Personal Agents find the issuer, Poppy 1.0 3.2), the same
 * metadata for the locale roots at their path-inserted URLs, and the
 * issuer's RFC 8414 metadata.
 *
 * Both are public, cacheable documents. Five minutes, like the MCP OAuth
 * metadata: long enough to spare the shop, short enough that a change of
 * sign-in types reaches Personal Agents the same hour.
 */
final readonly class DiscoveryController
{
    private const MAX_AGE = 300;

    public function __construct(
        private CompanyResolver $companies,
        private AgentJsonResponder $responder,
        private PageResourceCondition $pageResources,
    ) {}

    public function poppy(Request $request): Response
    {
        if (!$this->companies->settings()->enabled) {
            throw new NotFoundHttpException();
        }

        return $this->responder->respond($this->companies->resolve()->document->toArray(), maxAge: self::MAX_AGE, request: $request);
    }

    /** 404 without an authorization server: that says the shop has no issuer (3.2). */
    public function resource(Request $request): Response
    {
        $company = $this->companies->settings()->enabled ? $this->companies->resolve() : null;
        $server = $company?->server;
        if (null === $server) {
            throw new NotFoundHttpException();
        }

        return $this->responder->respond(self::withHeaderBearer($server->protectedResourceMetadata($company->domain)), maxAge: self::MAX_AGE, request: $request);
    }

    /**
     * The same metadata for a shop page at its RFC 9728 §3.1 path, `resource`
     * being the page's URL (§3.3). Which pages: see PageResourceCondition,
     * the route's condition; it is checked again here so the controller never
     * describes a path the route would not send.
     */
    public function pageResource(Request $request, string $page): Response
    {
        $company = $this->pageResources->serves($page) ? $this->companies->resolve() : null;
        $server = $company?->server;
        if (null === $server) {
            throw new NotFoundHttpException();
        }

        $metadata = $server->protectedResourceMetadata($company->domain);
        $metadata['resource'] .= '/'.$page;

        return $this->responder->respond(self::withHeaderBearer($metadata), maxAge: self::MAX_AGE, request: $request);
    }

    public function metadata(Request $request, string $issuerPath): Response
    {
        $company = $this->companies->settings()->enabled ? $this->companies->resolve() : null;
        $server = $company?->server;
        if (null === $server || AuthorizationServerMetadata::path($server->configuration->issuer) !== '/.well-known/oauth-authorization-server/'.$issuerPath) {
            throw new NotFoundHttpException();
        }

        return $this->responder->respond($server->metadata(), maxAge: self::MAX_AGE, request: $request);
    }

    /**
     * Session Tokens go in the Authorization header (Poppy 1.0, DPoP), never
     * in a form body or the query (RFC 9728 §2, RFC 6750 §2).
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private static function withHeaderBearer(array $metadata): array
    {
        return $metadata + ['bearer_methods_supported' => ['header']];
    }
}
