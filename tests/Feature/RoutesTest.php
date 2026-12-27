<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class RoutesTest extends TestCase
{
    public function test_welcome_page_loads(): void
    {
        $this->get('/')->assertOk();
    }

    public function test_api_user_requires_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_version_uses_the_cached_value(): void
    {
        Cache::forever('version', '5.12.34');
        $this->get('/api/version')->assertOk()->assertContent('5.12.34');
    }
}
