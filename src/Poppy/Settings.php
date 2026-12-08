<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Poppy;

use Koh\Poppy\Discovery\Scope;

/**
 * The bundle configuration as typed values. Built once from the processed
 * configuration array; the tree in KohSyliusPoppyBundle is where defaults and
 * meanings are documented.
 */
final readonly class Settings
{
    public const DEFAULT_READ_SCOPE = 'account:read';

    public const DEFAULT_WRITE_SCOPE = 'account:write';

    /** @var list<Scope> */
    public array $scopes;

    /**
     * @param list<string>               $domains
     * @param list<Scope>|null           $scopes        the shop's own scopes; null for the defaults
     * @param list<string>|null          $deviceScopes  the scopes Device Sign-In may grant; null for all
     * @param array<string, string|null> $excludedTasks task phrase => how to do it instead, or null
     * @param list<string>               $allowClients
     * @param list<string>               $blockClients
     */
    public function __construct(
        public bool $enabled = true,
        public bool $server = true,
        public ?string $organizationName = null,
        public ?string $issuer = null,
        public array $domains = [],
        ?array $scopes = null,
        public bool $directSignIn = true,
        public bool $deviceSignIn = true,
        public ?array $deviceScopes = [self::DEFAULT_READ_SCOPE],
        public bool $browserSession = true,
        public bool $webDisabled = false,
        public bool $webUnscoped = false,
        public bool $feedback = true,
        public array $excludedTasks = [],
        public bool $shopApi = false,
        public string $shopApiPrefix = '/api/v2/shop',
        public string $shopApiOpenApiPath = '/api/v2/docs.jsonopenapi',
        public string $shopApiDescription = 'Catalogue, cart, checkout, orders and addresses (Sylius Shop API)',
        public string $readScope = self::DEFAULT_READ_SCOPE,
        public string $writeScope = self::DEFAULT_WRITE_SCOPE,
        public int $accessTokenTtl = 3600,
        public int $sessionLifetime = 86400,
        public int $refreshTokenTtl = 7776000,
        public array $allowClients = [],
        public array $blockClients = [],
        public bool $dpopNonces = false,
    ) {
        $this->scopes = $scopes ?? self::defaultScopes();
    }

    /** @return list<Scope> */
    public static function defaultScopes(): array
    {
        return [
            new Scope(self::DEFAULT_READ_SCOPE, 'See your orders, addresses and account details. Needed to track an order or reuse a saved address; not needed to browse or check out as a guest.', Scope::CHANGES_NONE, true),
            new Scope(self::DEFAULT_WRITE_SCOPE, 'Place orders on your account and change your account details and addresses. Needed for any change to your account.', Scope::CHANGES_IRREVERSIBLE, true),
        ];
    }

    /** @param array<mixed> $config */
    public static function fromConfig(array $config): self
    {
        $signIn = self::map($config, 'sign_in');
        $shopApi = self::map($config, 'shop_api');
        $clients = self::map($config, 'clients');
        $web = self::map($config, 'web');

        $scopes = null;
        $configured = self::map($config, 'scopes');
        if ([] !== $configured) {
            $scopes = [];
            foreach ($configured as $name => $definition) {
                $definition = \is_array($definition) ? $definition : [];
                $scopes[] = new Scope(
                    (string) $name,
                    self::nullableString($definition, 'description') ?? (string) $name,
                    self::nullableString($definition, 'changes'),
                    isset($definition['personal_data']) && \is_bool($definition['personal_data']) ? $definition['personal_data'] : null,
                );
            }
        }

        $excluded = [];
        foreach (self::map($config, 'excluded_tasks') as $task => $instead) {
            $excluded[(string) $task] = \is_string($instead) && '' !== trim($instead) ? trim($instead) : null;
        }

        return new self(
            enabled: (bool) ($config['enabled'] ?? true),
            server: (bool) ($config['server'] ?? true),
            organizationName: self::nullableString($config, 'organization_name'),
            issuer: self::nullableString($config, 'issuer'),
            domains: self::strings($config, 'domains'),
            scopes: $scopes,
            directSignIn: (bool) ($signIn['direct'] ?? true),
            deviceSignIn: (bool) ($signIn['device'] ?? true),
            deviceScopes: \array_key_exists('device_scopes', $signIn) && null === $signIn['device_scopes'] ? null : self::strings($signIn, 'device_scopes', [self::DEFAULT_READ_SCOPE]),
            browserSession: (bool) ($web['browser_session'] ?? true),
            webDisabled: (bool) ($web['disabled'] ?? false),
            webUnscoped: (bool) ($web['unscoped'] ?? false),
            feedback: (bool) ($config['feedback'] ?? true),
            excludedTasks: $excluded,
            shopApi: (bool) ($shopApi['enabled'] ?? false),
            shopApiPrefix: self::nullableString($shopApi, 'prefix') ?? '/api/v2/shop',
            shopApiOpenApiPath: self::nullableString($shopApi, 'openapi_path') ?? '/api/v2/docs.jsonopenapi',
            shopApiDescription: self::nullableString($shopApi, 'description') ?? 'Sylius Shop API',
            readScope: self::nullableString($shopApi, 'read_scope') ?? self::DEFAULT_READ_SCOPE,
            writeScope: self::nullableString($shopApi, 'write_scope') ?? self::DEFAULT_WRITE_SCOPE,
            accessTokenTtl: self::integer($config, 'access_token_ttl', 3600),
            sessionLifetime: self::integer($config, 'session_lifetime', 86400),
            refreshTokenTtl: self::integer($config, 'refresh_token_ttl', 7776000),
            allowClients: self::strings($clients, 'allow'),
            blockClients: self::strings($clients, 'block'),
            dpopNonces: (bool) ($config['dpop_nonces'] ?? false),
        );
    }

    /**
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    private static function map(array $config, string $key): array
    {
        $value = $config[$key] ?? [];

        return \is_array($value) ? $value : [];
    }

    /** @param array<mixed> $config */
    private static function nullableString(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        return \is_string($value) && '' !== trim($value) ? trim($value) : null;
    }

    /** @param array<mixed> $config */
    private static function integer(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;

        return \is_int($value) ? $value : $default;
    }

    /**
     * @param array<mixed>  $config
     * @param list<string> $default
     *
     * @return list<string>
     */
    private static function strings(array $config, string $key, array $default = []): array
    {
        $value = $config[$key] ?? $default;
        if (!\is_array($value)) {
            return $default;
        }

        return array_values(array_filter($value, 'is_string'));
    }
}
