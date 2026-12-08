<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy;

use Koh\SyliusPoppy\Poppy\Settings;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * The Personal Agent Protocol (Poppy 1.0) for a Sylius shop.
 *
 * Every channel is its own Company by default: its issuer is
 * https://{channel hostname}/poppy and its poppy.json names only that host. A
 * shop whose channels are one Company — one customer base, one account per
 * person — sets `issuer` and `domains` explicitly, and every channel then
 * serves the same `auth`.
 */
final class KohSyliusPoppyBundle extends AbstractBundle
{
    protected string $extensionAlias = 'koh_poppy';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', [
                'migrations_paths' => [
                    'Koh\\SyliusPoppy\\Migrations' => \dirname(__DIR__).'/migrations',
                ],
            ]);
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')
                    ->defaultTrue()
                    ->info('Serve /.well-known/poppy.json at all. Off answers 404 there and on every Poppy endpoint.')
                ->end()
                ->booleanNode('server')
                    ->defaultTrue()
                    ->info('Run the authorization server: Sessions, sign-in, the Shop API and browser sessions. Off declares the website alone (web: {}), which is a complete answer as well.')
                ->end()
                ->scalarNode('organization_name')
                    ->defaultNull()
                    ->info('The name Personal Agents show their Users. null: the channel name.')
                ->end()
                ->scalarNode('issuer')
                    ->defaultNull()
                    ->info('A fixed issuer for every channel, such as https://shop.example/poppy. null: one issuer per channel, https://{channel hostname}/poppy. Never change it once agents use it: their User IDs and refresh tokens are bound to it.')
                ->end()
                ->arrayNode('domains')
                    ->info('With a fixed issuer: every domain that selects it (protected_resources). Ignored without one.')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('scopes')
                    ->info('The shop\'s own scopes (Poppy 1.0, 4.7), keyed by name: a description a customer and a model understand, and optionally hints (changes: none, reversible or irreversible; personal_data: true or false — both or neither). Empty: account:read and account:write. poppy:browser-sign-in is added when browser join and sign-in are on.')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('description')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('changes')->defaultNull()->info('none, reversible or irreversible')->end()
                            ->booleanNode('personal_data')->defaultNull()->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('sign_in')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('direct')
                            ->defaultTrue()
                            ->info('Offer Direct Sign-In: the customer signs in and approves on the shop\'s own page.')
                        ->end()
                        ->booleanNode('device')
                            ->defaultTrue()
                            ->info('Offer Device Sign-In: the customer enters a code on the shop\'s page, on any device.')
                        ->end()
                        ->arrayNode('device_scopes')
                            ->info('The scopes Device Sign-In, the cross-device flow, may grant.')
                            ->scalarPrototype()->end()
                            ->defaultValue([Settings::DEFAULT_READ_SCOPE])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('web')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('browser_session')
                            ->defaultTrue()
                            ->info('Let a Personal Agent\'s browser join its Session (web.browser_session_endpoint). Needs the authenticator on the shop firewall, see the README.')
                        ->end()
                        ->booleanNode('disabled')
                            ->defaultFalse()
                            ->info('Ask Personal Agents not to browse the website and to use the Shop API instead (web.disabled). Needs shop_api.enabled.')
                        ->end()
                        ->booleanNode('unscoped')
                            ->defaultFalse()
                            ->info('The website gives a joined browser the account\'s full access instead of applying the read and write scopes (web.unscoped).')
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('feedback')
                    ->defaultTrue()
                    ->info('Accept reports of tasks agents could not do (feedback.endpoint in the tasks response), listed in the admin.')
                ->end()
                ->arrayNode('excluded_tasks')
                    ->info('Tasks the shop chose not to offer through the protocol (Poppy 1.0, 9.1), each with how to do it instead, or null.')
                    ->useAttributeAsKey('task')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('shop_api')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                            ->info('List the Sylius Shop API in poppy.json and accept the Session header and access tokens on it. Needs the authenticator on the api_shop firewall, see the README.')
                        ->end()
                        ->scalarNode('prefix')
                            ->defaultValue('/api/v2/shop')
                            ->info('Path prefix of the Shop API, where Poppy requests are accepted.')
                        ->end()
                        ->scalarNode('openapi_path')
                            ->defaultValue('/api/v2/docs.jsonopenapi')
                            ->info('Path of the OpenAPI description Personal Agents read.')
                        ->end()
                        ->scalarNode('description')
                            ->defaultValue('Catalogue, cart, checkout, orders and addresses (Sylius Shop API)')
                        ->end()
                        ->scalarNode('read_scope')
                            ->defaultValue(Settings::DEFAULT_READ_SCOPE)
                            ->info('The scope a signed-in agent needs to read the customer\'s data, on the Shop API and the website.')
                        ->end()
                        ->scalarNode('write_scope')
                            ->defaultValue(Settings::DEFAULT_WRITE_SCOPE)
                            ->info('The scope a signed-in agent needs to change anything.')
                        ->end()
                    ->end()
                ->end()
                ->integerNode('access_token_ttl')->defaultValue(3600)->min(60)->max(86400)->end()
                ->integerNode('session_lifetime')->defaultValue(86400)->min(3600)->info('How long a Session lasts, in seconds.')->end()
                ->integerNode('refresh_token_ttl')
                    ->defaultValue(7776000)
                    ->min(0)
                    ->info('Lifetime of a refresh token in seconds (90 days). 0: until the customer disconnects the agent.')
                ->end()
                ->arrayNode('clients')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('allow')
                            ->info('client_id URLs or hosts. Non-empty: only these Personal Agents are accepted.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('block')
                            ->info('client_id URLs or hosts that are refused.')
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('dpop_nonces')
                    ->defaultFalse()
                    ->info('Require server-issued DPoP nonces, so proofs cannot be made in advance.')
                ->end()
                ->arrayNode('rate_limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append(self::limit('token', 60, '1 minute'))
                        ->append(self::limit('revoke', 30, '1 minute'))
                        ->append(self::limit('device', 10, '1 minute'))
                        ->append(self::limit('feedback', 20, '1 hour'))
                        ->append(self::limit('device_page', 10, '10 minutes'))
                    ->end()
                ->end()
                ->scalarNode('table_prefix')->defaultValue('koh_poppy_')->cannotBeEmpty()->end()
            ->end();
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->setParameter('koh_poppy.config', $config);
        $builder->setParameter('koh_poppy.table_prefix', (string) ($config['table_prefix'] ?? 'koh_poppy_'));
        $builder->setParameter('koh_poppy.rate_limits', $config['rate_limits'] ?? []);

        $container->import('../config/services.php');
    }

    private static function limit(string $name, int $limit, string $interval): ArrayNodeDefinition
    {
        $node = (new TreeBuilder($name))->getRootNode();
        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->integerNode('limit')->min(0)->defaultValue($limit)->info('0 disables the limit.')->end()
                ->scalarNode('interval')->defaultValue($interval)->end()
            ->end();

        return $node;
    }
}
