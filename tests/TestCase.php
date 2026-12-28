<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Las pruebas validan props de Inertia, no el bundle: así no dependen
        // de que exista public/build (CI arma el frontend en otro job).
        $this->withoutVite();
    }
}
