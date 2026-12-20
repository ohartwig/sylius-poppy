<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Tests;

use Koh\SyliusPoppy\Routing\PageResourceCondition;
use Koh\SyliusPoppy\Tests\Support\ShopKit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\Matcher\ExpressionLanguageProvider;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;

/**
 * The bundle's routes as the application loads them: first, followed by
 * koh/sylius-mcp-oauth's suffix route, which matches any path and describes
 * only `_mcp`. The page route has to let everything but a locale root through.
 */
final class RoutingTest extends TestCase
{
    private const MCP_SUFFIX_ROUTE = 'mcp_oauth_metadata_protected_resource_path';

    /** @return iterable<string, array{string, string}> */
    public static function paths(): iterable
    {
        yield 'locale root' => ['/.well-known/oauth-protected-resource/de_DE/', 'koh_poppy_page_resource_metadata'];
        yield 'locale root without the slash' => ['/.well-known/oauth-protected-resource/en_US', 'koh_poppy_page_resource_metadata'];
        yield 'the MCP resource is not shadowed' => ['/.well-known/oauth-protected-resource/_mcp', self::MCP_SUFFIX_ROUTE];
        yield 'a locale-shaped MCP path is not shadowed' => ['/.well-known/oauth-protected-resource/mcp', self::MCP_SUFFIX_ROUTE];
        yield 'a locale the channel does not have' => ['/.well-known/oauth-protected-resource/fr_FR/', self::MCP_SUFFIX_ROUTE];
        yield 'a page below the locale root' => ['/.well-known/oauth-protected-resource/de_DE/products', self::MCP_SUFFIX_ROUTE];
        yield 'the domain document' => ['/.well-known/oauth-protected-resource', 'koh_poppy_resource_metadata'];
    }

    #[DataProvider('paths')]
    public function testWhichRouteAnswers(string $path, string $route): void
    {
        self::assertSame($route, $this->matcher(['de_DE', 'en_US'])->match($path)['_route']);
    }

    public function testThePageIsPassedToTheController(): void
    {
        self::assertSame('de_DE/', $this->matcher(['de_DE'])->match('/.well-known/oauth-protected-resource/de_DE/')['page']);
    }

    /** @param list<string> $localeCodes */
    private function matcher(array $localeCodes): UrlMatcher
    {
        $routes = (new PhpFileLoader(new FileLocator(\dirname(__DIR__).'/config')))->load('routes.php');
        $routes->add(self::MCP_SUFFIX_ROUTE, (new Route('/.well-known/oauth-protected-resource/{resource}', requirements: ['resource' => '.+']))->setMethods(['GET', 'HEAD']));

        $kit = new ShopKit($this->createStub(ChannelInterface::class), localeCodes: $localeCodes);
        $conditions = [PageResourceCondition::ALIAS => new PageResourceCondition($kit->contexts, $kit->companies->settings())];
        $functions = new ServiceLocator(['service' => static fn (): \Closure => static fn (string $id): object => $conditions[$id]]);

        $context = new RequestContext();
        $context->setParameter('_functions', $functions);
        $matcher = new UrlMatcher($routes, $context);
        $matcher->addExpressionLanguageProvider(new ExpressionLanguageProvider($functions));

        return $matcher;
    }
}
