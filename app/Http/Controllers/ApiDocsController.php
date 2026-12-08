<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the API reference and the OpenAPI spec with the base URL taken
 * from APP_URL, so the examples always point at this installation.
 *
 * The source files live in resources/docs and use the placeholder
 * http://127.0.0.1:8000/api, which is replaced on the way out.
 */
class ApiDocsController extends Controller
{
    private const PLACEHOLDER = 'http://127.0.0.1:8000/api';

    public function page(): Response
    {
        return response($this->render('api-docs.html'))
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function spec(): Response
    {
        return response($this->render('openapi.yaml'))
            ->header('Content-Type', 'application/yaml; charset=UTF-8');
    }

    public static function baseUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api';
    }

    private function render(string $file): string
    {
        $content = file_get_contents(resource_path('docs/'.$file));

        $content = str_replace(
            'description: Local development (php artisan serve)',
            'description: This installation (APP_URL)',
            $content,
        );

        return str_replace(self::PLACEHOLDER, self::baseUrl(), $content);
    }
}
