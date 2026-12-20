<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Tests;

use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusPoppy\Controller\DiscoveryController;
use Koh\Poppy\Discovery\Scope;
use Koh\SyliusPoppy\Poppy\Settings;
use Koh\SyliusPoppy\Routing\PageResourceCondition;
use Koh\SyliusPoppy\Tests\Support\ShopKit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DiscoveryTest extends TestCase
{
    public function testThePoppyDocumentOfAChannel(): void
    {
        $document = $this->document(new Settings(shopApi: true));

        self::assertSame('1.0', $document['protocol_version']);
        self::assertSame(['name' => 'Example Shop', 'domain' => 'shop.example'], $document['organization']);
        $auth = $document['auth'];
        self::assertIsArray($auth);
        self::assertSame('https://shop.example/poppy', $auth['issuer']);
        self::assertSame(['account:read', 'account:write', 'poppy:browser-sign-in'], array_keys((array) $auth['scopes']));
        self::assertSame(['changes' => 'irreversible', 'personal_data' => true], ((array) $auth['scope_hints'])['account:write'] ?? null);
        self::assertArrayNotHasKey('direct', $auth);
        self::assertSame(['browser_session_endpoint' => 'https://shop.example/poppy/browser-session'], $document['web']);
        self::assertSame(['endpoint' => 'https://shop.example/poppy/tasks'], $document['tasks']);
        self::assertArrayNotHasKey('feedback', $document, 'feedback.endpoint is in the tasks response since 0.4');
        self::assertSame([['type' => 'openapi', 'url' => 'https://shop.example/api/v2/docs.jsonopenapi', 'description' => 'Catalogue, cart, checkout, orders and addresses (Sylius Shop API)']], $document['apis']);
    }

    public function testTheShopDefinesItsOwnScopes(): void
    {
        $document = $this->document(new Settings(scopes: [new Scope('orders', 'Your orders', Scope::CHANGES_NONE, true)], deviceScopes: ['orders'], browserSession: false));

        self::assertSame(['orders' => 'Your orders'], ((array) $document['auth'])['scopes'] ?? null);
    }

    public function testWebDisabledAndUnscoped(): void
    {
        self::assertSame(['disabled' => true], $this->document(new Settings(shopApi: true, webDisabled: true))['web']);
        self::assertSame(['browser_session_endpoint' => 'https://shop.example/poppy/browser-session', 'unscoped' => true], $this->document(new Settings(webUnscoped: true))['web']);
        self::assertSame(['browser_session_endpoint' => 'https://shop.example/poppy/browser-session'], $this->document(new Settings(webDisabled: true))['web'], 'web.disabled needs an API to point to');
    }

    public function testWithoutTheServerTheWebsiteAloneIsDeclared(): void
    {
        self::assertSame(
            ['protocol_version' => '1.0', 'organization' => ['name' => 'Example Shop', 'domain' => 'shop.example'], 'web' => []],
            $this->document(new Settings(server: false)),
        );
    }

    public function testAHostWithoutHttpsDeclaresTheWebsiteAlone(): void
    {
        $document = $this->document(new Settings(), 'http://10.0.0.5');

        self::assertArrayNotHasKey('auth', $document);
    }

    public function testAFixedIssuerNamesOnlyItsDomains(): void
    {
        $listed = $this->document(new Settings(issuer: 'https://shop.example/poppy', domains: ['shop.example', 'shop.example.at']));
        self::assertSame('https://shop.example/poppy', $listed['auth']['issuer'] ?? null);

        $unlisted = $this->document(new Settings(issuer: 'https://shop.example/poppy', domains: ['shop.example']), 'https://shop.example.at');
        self::assertArrayNotHasKey('auth', $unlisted, 'a channel the issuer does not list cannot name it');
    }

    public function testNoSignInTypesMeansSignedOutSessionsOnly(): void
    {
        $document = $this->document(new Settings(directSignIn: false, deviceSignIn: false, browserSession: false, feedback: false));

        $auth = (array) $document['auth'];
        self::assertTrue($auth['disabled'] ?? null);
        self::assertSame(['account:read', 'account:write'], array_keys((array) $auth['scopes']), 'no browser scope without browser join');
        self::assertSame([], $document['web']);
        self::assertArrayNotHasKey('tasks', $document);
    }

    public function testTheIssuerMetadataIsServedAtItsRfc8414Path(): void
    {
        $kit = new ShopKit($this->channel());
        $controller = self::controller($kit);

        $response = $controller->metadata(new Request(), 'poppy');
        $metadata = ShopKit::json($response);
        self::assertSame('https://shop.example/poppy', $metadata['issuer']);
        self::assertSame(['https://shop.example'], $metadata['protected_resources']);
        self::assertArrayNotHasKey('poppy_domains', $metadata);
        self::assertSame('https://shop.example/poppy/token', $metadata['token_endpoint']);
        self::assertSame(300, $response->getMaxAge());

        $this->expectException(NotFoundHttpException::class);
        $controller->metadata(new Request(), 'other');
    }

    public function testTheProtectedResourceMetadataNamesTheIssuer(): void
    {
        $kit = new ShopKit($this->channel());
        $response = self::controller($kit)->resource(new Request());

        self::assertSame(['resource' => 'https://shop.example', 'authorization_servers' => ['https://shop.example/poppy'], 'scopes_supported' => ['account:read', 'account:write', 'poppy:browser-sign-in'], 'bearer_methods_supported' => ['header']], ShopKit::json($response));

        $this->expectException(NotFoundHttpException::class);
        self::controller(new ShopKit($this->channel(), new Settings(server: false)))->resource(new Request());
    }

    public function testALocaleRootIsDescribedAtItsPathInsertedUrl(): void
    {
        $kit = new ShopKit($this->channel(), localeCodes: ['de_DE', 'en_US']);
        $controller = self::controller($kit);

        $response = $controller->pageResource(new Request(), 'de_DE/');
        self::assertSame(
            ['resource' => 'https://shop.example/de_DE/', 'authorization_servers' => ['https://shop.example/poppy'], 'scopes_supported' => ['account:read', 'account:write', 'poppy:browser-sign-in'], 'bearer_methods_supported' => ['header']],
            ShopKit::json($response),
            'RFC 9728 §3.3: resource is the URL the metadata URL was built from, trailing slash included',
        );
        self::assertSame(300, $response->getMaxAge());
        self::assertSame('https://shop.example/en_US', ShopKit::json($controller->pageResource(new Request(), 'en_US'))['resource']);
        self::assertSame('https://shop.example', ShopKit::json($controller->resource(new Request()))['resource'], 'the domain document keeps the bare origin (Poppy 1.0 3.2)');
    }

    /** @return iterable<string, array{string}> */
    public static function pathsThatAreNotLocaleRoots(): iterable
    {
        yield 'the MCP resource' => ['_mcp'];
        yield 'a locale the channel does not have' => ['fr_FR/'];
        yield 'a page below the locale root' => ['de_DE/products'];
        yield 'a word shaped like a locale' => ['mcp'];
        yield 'empty' => [''];
    }

    #[DataProvider('pathsThatAreNotLocaleRoots')]
    public function testOnlyTheChannelsLocaleRootsAreDescribed(string $page): void
    {
        $kit = new ShopKit($this->channel(), localeCodes: ['de_DE', 'en_US']);
        self::assertFalse((new PageResourceCondition($kit->contexts, $kit->companies->settings()))->serves($page));

        $this->expectException(NotFoundHttpException::class);
        self::controller($kit)->pageResource(new Request(), $page);
    }

    public function testWithoutTheChannelsLocaleListTheCurrentLocaleCounts(): void
    {
        $kit = new ShopKit($this->channel());

        self::assertSame('https://shop.example/de_DE/', ShopKit::json(self::controller($kit)->pageResource(new Request(), 'de_DE/'))['resource']);
    }

    public function testWithoutAnIssuerNoPageIsDescribed(): void
    {
        $this->expectException(NotFoundHttpException::class);
        self::controller(new ShopKit($this->channel(), new Settings(server: false), localeCodes: ['de_DE']))->pageResource(new Request(), 'de_DE/');
    }

    public function testDisabledDescribesNoPage(): void
    {
        $kit = new ShopKit($this->channel(), new Settings(enabled: false), localeCodes: ['de_DE']);
        self::assertFalse((new PageResourceCondition($kit->contexts, $kit->companies->settings()))->serves('de_DE/'));
    }

    public function testDisabledAnswers404(): void
    {
        $controller = self::controller(new ShopKit($this->channel(), new Settings(enabled: false)));

        $this->expectException(NotFoundHttpException::class);
        $controller->poppy(new Request());
    }

    /** @return array<string, mixed> */
    private function document(Settings $settings, string $baseUrl = ShopKit::BASE): array
    {
        $controller = self::controller(new ShopKit($this->channel(), $settings, $baseUrl));

        return ShopKit::json($controller->poppy(new Request()));
    }

    private static function controller(ShopKit $kit): DiscoveryController
    {
        return new DiscoveryController($kit->companies, new AgentJsonResponder(), new PageResourceCondition($kit->contexts, $kit->companies->settings()));
    }

    private function channel(): ChannelInterface
    {
        $channel = $this->createStub(ChannelInterface::class);
        $channel->method('getName')->willReturn('Example Shop');
        $channel->method('getCode')->willReturn('WEB');

        return $channel;
    }
}
