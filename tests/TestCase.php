<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // ponytail: sqlite has no initcap(); register it so categoryBreakdown() queries run in tests
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('initcap', fn ($s) => $s === null ? null : ucwords(strtolower($s)));
        }
    }
}
