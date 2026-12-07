<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    /** Nenhum teste grava no bucket de verdade. */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments');
    }
}
