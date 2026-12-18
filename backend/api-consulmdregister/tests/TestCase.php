<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    // Antes de que RefreshDatabase borre algo, exige una base cuyo nombre termine en "_test"
    protected function setUpTraits()
    {
        $database = (string) config('database.connections.' . config('database.default') . '.database');

        if (!str_ends_with($database, '_test')) {
            throw new RuntimeException("Las pruebas solo corren contra una base *_test; la configurada es \"{$database}\".");
        }

        return parent::setUpTraits();
    }
}
