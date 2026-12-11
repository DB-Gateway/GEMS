<?php

namespace Getms;

use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use RuntimeException;

abstract class IsolatedDatabaseTestCase extends LaravelTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $configuration = $app->make('config');
        $default = $configuration->get('database.default');
        $connection = is_string($default)
            ? $configuration->get('database.connections.'.$default)
            : null;

        if (! is_array($connection)) {
            throw new RuntimeException('Tests require a configured SQLite in-memory database.');
        }

        // createApplication finishes before Laravel sets up RefreshDatabase.
        // Inspect configuration only; never open a database connection here.
        self::assertIsolatedConnection($connection);

        return $app;
    }

    public static function assertIsolatedConnection(array $connection): void
    {
        if (($connection['driver'] ?? null) !== 'sqlite'
            || ($connection['database'] ?? null) !== ':memory:'
            || ! in_array($connection['url'] ?? null, [null, ''], true)) {
            throw new RuntimeException('Refusing to run tests: the default database must use SQLite :memory: with no database URL.');
        }
    }
}
