<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Http::preventStrayRequests(false);
        parent::tearDown();
    }

    /**
     * Clear any previously stacked Http::fake() callbacks and recorded requests
     * while preserving stray-request protection for unstubbed URLs.
     */
    protected function resetHttpFake(): void
    {
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
    }
}
