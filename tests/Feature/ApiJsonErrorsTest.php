<?php

namespace Tests\Feature;

use Tests\TestCase;

// Requests here use get()/post(), which send a browser-like Accept header (text/html), not application/json
class ApiJsonErrorsTest extends TestCase
{
    public function test_a_protected_route_without_the_accept_header_returns_a_json_401_not_a_500(): void
    {
        $this->get('/api/v1/me')
            ->assertStatus(401)
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_validation_errors_without_the_accept_header_are_json_not_a_redirect(): void
    {
        $this->post('/api/v1/auth/password/forgot', [])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors('email');
    }

    public function test_an_unknown_api_route_without_the_accept_header_returns_a_json_404(): void
    {
        $this->get('/api/v1/does-not-exist')
            ->assertStatus(404)
            ->assertHeader('Content-Type', 'application/json');
    }
}
