<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Isolation\Database;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Feroz\MultiTenancyBundle\Exception\InvalidTenantIdentifierException;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;

/**
 * Produces connection parameters for a tenant from a DSN template.
 *
 * The identifier is substituted into a DSN and, during provisioning, into
 * CREATE DATABASE, so it is re-validated here rather than trusted: the registry
 * is not necessarily the only source of tenants.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class TenantDsnResolver
{
    public const string PLACEHOLDER = '%identifier%';

    private readonly DsnParser $parser;

    /**
     * @param array<string, string> $schemeMapping DSN scheme to DBAL driver
     */
    public function __construct(
        private readonly string $dsnTemplate,
        array $schemeMapping = self::DEFAULT_SCHEMES,
    ) {
        $this->parser = new DsnParser($schemeMapping);
    }

    public const array DEFAULT_SCHEMES = [
        'mysql' => 'pdo_mysql',
        'mysql2' => 'pdo_mysql',
        'postgres' => 'pdo_pgsql',
        'postgresql' => 'pdo_pgsql',
        'pgsql' => 'pdo_pgsql',
        'sqlite' => 'pdo_sqlite',
        'sqlite3' => 'pdo_sqlite',
    ];

    /**
     * @param Params $defaults connection params to fall back on
     *
     * @return Params
     */
    public function resolve(TenantInterface $tenant, array $defaults = []): array
    {
        $identifier = $tenant->getIdentifier();

        if (1 !== preg_match(Tenant::IDENTIFIER_PATTERN, $identifier)) {
            throw InvalidTenantIdentifierException::forIdentifier($identifier);
        }

        $dsn = str_replace(self::PLACEHOLDER, $identifier, $this->dsnTemplate);

        // Tenant params win: anything the template specifies must not be
        // silently overridden by the default connection's settings.
        $params = [...$defaults, ...$this->parser->parse($dsn)];

        return $this->restoreAbsolutePath($dsn, $params);
    }

    /**
     * DsnParser rewrites `sqlite:///abs/path` to `sqlite://localhost/abs/path`
     * before parsing, so parse_url() reports the path without its leading
     * slash and the file cannot be opened. Restore it when the DSN clearly
     * meant an absolute path.
     *
     * @param Params $params
     *
     * @return Params
     */
    private function restoreAbsolutePath(string $dsn, array $params): array
    {
        if (!isset($params['path']) || !\is_string($params['path'])) {
            return $params;
        }

        if (str_starts_with($params['path'], '/')) {
            return $params;
        }

        if (1 === preg_match('#^[a-z0-9+.-]+://(?:localhost)?/#i', $dsn)) {
            $params['path'] = '/'.$params['path'];
        }

        return $params;
    }
}
