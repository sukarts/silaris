<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Aucun test ne sort sur le réseau : un appel non simulé (Odoo de SAHA, compagnies maritimes…) échoue tout de suite.
        Http::preventStrayRequests();
    }
}
