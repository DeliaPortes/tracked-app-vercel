<?php

namespace Tests\Feature;

use Tests\TestCase;

class UnauthenticatedApiRequestTest extends TestCase
{
    public function test_protected_api_routes_return_json_unauthorized_responses(): void
    {
        $this->getJson('/api/messages/recipients')
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'Unauthenticated.']);
    }
}
