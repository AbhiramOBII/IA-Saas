<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiDocsTest extends TestCase
{
    /** @test */
    public function docs_page_uses_app_url_as_base(): void
    {
        config(['app.url' => 'https://admin.example.com/']);

        $this->get('/api-docs')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('value="https://admin.example.com/api"', false)
            ->assertDontSee('127.0.0.1:8000');

        $this->get('/api-docs.html')->assertOk()->assertSee('https://admin.example.com/api', false);
    }

    /** @test */
    public function openapi_spec_uses_app_url_as_server(): void
    {
        config(['app.url' => 'https://admin.example.com']);

        $this->get('/openapi.yaml')
            ->assertOk()
            ->assertSee('- url: https://admin.example.com/api', false)
            ->assertDontSee('127.0.0.1:8000');
    }
}
