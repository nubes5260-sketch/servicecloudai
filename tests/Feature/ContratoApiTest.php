<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Contrato OpenAPI (public/api-docs/openapi.yaml), Swagger UI y colección de Postman. */
class ContratoApiTest extends TestCase
{
    private function rutasDocumentadas(): array
    {
        $yaml = file_get_contents(public_path('api-docs/openapi.yaml'));
        preg_match_all('/^  (\/[^\s:]*):\s*$/m', $yaml, $coincidencias);

        return array_map(fn (string $ruta) => preg_replace('/\{[^}]+\}/', '{}', $ruta), $coincidencias[1]);
    }

    public function test_la_pagina_de_documentacion_es_publica_y_carga_el_contrato(): void
    {
        $this->get('/api/docs')
            ->assertOk()
            ->assertSee('swagger-ui', false)
            ->assertSee(asset('api-docs/openapi.yaml'), false)
            ->assertSee('ServiceCloudAI.postman_collection.json', false);
    }

    public function test_cada_ruta_de_la_api_core_esta_documentada(): void
    {
        $documentadas = $this->rutasDocumentadas();
        $rutasApi = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($ruta) => '/'.$ruta->uri())
            ->filter(fn (string $uri) => str_starts_with($uri, '/api/v1/'))
            ->map(fn (string $uri) => preg_replace('/\{[^}]+\}/', '{}', $uri))
            ->unique();

        $this->assertNotEmpty($rutasApi);
        foreach ($rutasApi as $uri) {
            $this->assertContains($uri, $documentadas, "La ruta $uri no está en public/api-docs/openapi.yaml");
        }
    }

    public function test_el_contrato_documenta_los_tres_microservicios(): void
    {
        $documentadas = $this->rutasDocumentadas();

        foreach (['/api/v1/token', '/api/ia/v1/clasificar', '/api/ia/v1/tickets/{}/analizar', '/api/reportes/v1/kpis', '/up'] as $ruta) {
            $this->assertContains($ruta, $documentadas);
        }
    }

    public function test_la_coleccion_de_postman_es_valida_y_usa_el_token_de_la_coleccion(): void
    {
        $coleccion = json_decode(file_get_contents(public_path('api-docs/ServiceCloudAI.postman_collection.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('bearer', $coleccion['auth']['type']);
        $this->assertSame('{{token}}', $coleccion['auth']['bearer'][0]['value']);
        $peticiones = collect($coleccion['item'])->flatMap(fn ($grupo) => $grupo['item']);
        $this->assertGreaterThanOrEqual(25, $peticiones->count());
        $this->assertTrue($peticiones->every(fn ($p) => str_starts_with($p['request']['url']['raw'], '{{base_url}}/')));
    }
}
