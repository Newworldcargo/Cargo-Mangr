<?php

namespace Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class BrandedErrorsTest extends TestCase
{
    public function test_browser_errors_show_the_brand_and_keep_their_http_status_and_headers(): void
    {
        config(['app.debug' => false]);

        Route::get('/test-errors/scope', function () {
            throw new AuthorizationException('private staff details');
        });
        Route::post('/test-errors/session', function () {
            throw new TokenMismatchException;
        });
        Route::get('/test-errors/failure', function () {
            throw new RuntimeException('private connection details');
        });
        Route::get('/test-errors/limit', fn () => abort(429, '', ['Retry-After' => '45']));
        Route::get('/test-errors/maintenance', fn () => abort(503, '', ['Retry-After' => '90']));
        Route::get('/test-errors/generic', fn () => abort(451));

        $this->get('/test-errors/scope')->assertForbidden()->assertSee('New World Cargo')
            ->assertSee('have access to this page')->assertDontSee('private staff details');
        $this->get('/test-errors/missing')->assertNotFound()->assertSee('Page not found')->assertSee('Go to dashboard');
        $this->post('/test-errors/session')->assertStatus(419)->assertSee('Your session has expired')
            ->assertSee('/en/admin/login');
        $this->get('/test-errors/limit')->assertStatus(429)->assertHeader('Retry-After', '45')->assertSee('Too many attempts');
        $this->get('/test-errors/failure')->assertStatus(500)->assertSee('load this page')->assertDontSee('private connection details');
        $this->get('/test-errors/maintenance')->assertStatus(503)->assertHeader('Retry-After', '90')->assertSee('back shortly');
        $this->get('/test-errors/generic')->assertStatus(451)->assertSee('Error 451')->assertSee('New World Cargo');
    }

    public function test_json_errors_keep_their_api_response(): void
    {
        config(['app.debug' => false]);
        Route::get('/test-errors/json', fn () => abort(403, 'Forbidden'));

        $this->getJson('/test-errors/json')->assertForbidden()->assertExactJson(['message' => 'Forbidden']);
    }
}
