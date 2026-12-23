<?php

namespace Tests\Feature;

use App\Models\CategoriaTicket;
use App\Models\Ticket;
use App\Services\CargaTecnicos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ActuaComo;
use Tests\TestCase;

/**
 * Asignación por especialidad: la IA clasifica el ticket antes de asignarlo y se elige al técnico
 * de esa categoría (según su cargo) con menor carga. En la demo, María Peña es «Técnica de aplicaciones»
 * y Kevin Rojas «Técnico de infraestructura».
 */
class AsignacionPorEspecialidadTest extends TestCase
{
    use ActuaComo, RefreshDatabase;

    private const IA = 'http://ia.test';

    private function orgId(): int
    {
        return $this->usuario('lucia.vega@andesmarket.pe')->organizacion_id;
    }

    private function categoria(string $nombre): CategoriaTicket
    {
        return CategoriaTicket::where('organizacion_id', $this->orgId())->where('nombre', $nombre)->firstOrFail();
    }

    /** La IA responde con la categoría y la confianza indicadas. */
    private function iaClasifica(?string $categoria, float $confianza): void
    {
        config(['servicecloud.microservicios.ia' => self::IA, 'servicecloud.microservicios.clave' => 'clave-de-pruebas']);
        $categoriaId = $categoria ? $this->categoria($categoria)->id : null;
        Http::fake([self::IA.'/*' => fn () => Http::response([
            'clasificacion' => ['id' => 1, 'tipo' => 'Incidente', 'confianza' => $confianza, 'categoria_id' => $categoriaId, 'prioridad_sugerida' => 'media'],
            'recomendacion' => null, 'fuentes' => [],
        ])]);
    }

    private function crear(array $datos = []): Ticket
    {
        $this->como('lucia.vega@andesmarket.pe')->ajax()->post('/tickets', $datos + [
            'titulo' => 'Falla en el sistema', 'descripcion' => 'Detalle de la falla.', 'tipo' => 'incidente', 'impacto' => 'bajo', 'urgencia' => 'media',
        ])->assertOk();

        return Ticket::latest('id')->firstOrFail();
    }

    private function editarCategoria(Ticket $ticket, string $categoria): void
    {
        $this->como('ana.torres@andesmarket.pe')->ajax()->put("/tickets/{$ticket->codigo}", [
            'titulo' => $ticket->titulo, 'descripcion' => $ticket->descripcion, 'tipo' => $ticket->tipo->value,
            'impacto' => $ticket->impacto->value, 'urgencia' => $ticket->urgencia->value,
            'categoria_id' => $this->categoria($categoria)->id, 'tecnico_id' => $ticket->tecnico_id,
        ])->assertOk();
    }

    public function test_el_cargo_define_la_especialidad_sin_importar_mayusculas_ni_tildes(): void
    {
        $this->assertTrue(CargaTecnicos::coincide('Técnico de INFRAESTRUCTURA', 'Infraestructura'));
        $this->assertTrue(CargaTecnicos::coincide('Tecnica de aplicaciones', 'Aplicaciones'));
        $this->assertFalse(CargaTecnicos::coincide('General', 'Redes'));
        $this->assertFalse(CargaTecnicos::coincide(null, 'Redes'));
        $this->assertSame('Bases de datos', CargaTecnicos::especialidadDe('DBA · bases de datos', ['Redes', 'Bases de datos']));
    }

    public function test_la_ia_clasifica_antes_de_asignar_y_elige_al_especialista(): void
    {
        $this->iaClasifica('Infraestructura', 0.92);
        $ticket = $this->crear();

        $this->assertSame($this->categoria('Infraestructura')->id, $ticket->categoria_id);
        $this->assertSame($this->usuario('kevin.rojas@andesmarket.pe')->id, $ticket->tecnico_id);
        $this->assertTrue($ticket->asignaciones()->where('motivo', 'like', 'Asignación automática por especialidad en Infraestructura y menor carga, con %')->exists());
        $this->assertTrue($ticket->historial()->where('campo', 'tecnico')->where('valor_nuevo', 'like', 'Kevin Rojas por especialidad en Infraestructura%')->exists());
    }

    public function test_con_confianza_baja_se_asigna_solo_por_carga(): void
    {
        $this->iaClasifica('Infraestructura', 0.3);
        $ticket = $this->crear();

        $this->assertSame($this->categoria('Infraestructura')->id, $ticket->categoria_id, 'La categoría sugerida se guarda igual');
        $this->assertTrue($ticket->asignaciones()->where('motivo', 'like', 'Asignación automática por menor carga, con %')->exists());
    }

    public function test_si_la_ia_no_responde_el_ticket_se_asigna_por_carga(): void
    {
        config(['servicecloud.microservicios.ia' => self::IA]);
        Http::fake([self::IA.'/*' => Http::response(['detail' => 'error'], 500)]);
        $ticket = $this->crear();

        $this->assertNull($ticket->categoria_id);
        $this->assertNotNull($ticket->tecnico_id);
        $this->assertTrue($ticket->asignaciones()->where('motivo', 'like', 'Asignación automática por menor carga, con %')->exists());
    }

    public function test_la_categoria_elegida_por_el_usuario_manda_sobre_la_ia(): void
    {
        $this->iaClasifica('Infraestructura', 0.95);
        $ticket = $this->crear(['categoria_id' => $this->categoria('Aplicaciones')->id]);

        $this->assertSame($this->categoria('Aplicaciones')->id, $ticket->categoria_id);
        $this->assertSame($this->usuario('maria.pena@andesmarket.pe')->id, $ticket->tecnico_id);
    }

    public function test_sin_especialistas_de_la_categoria_se_asigna_por_carga(): void
    {
        $this->iaClasifica('Redes', 0.9);
        $esperado = app(CargaTecnicos::class)->elegir($this->orgId());
        $ticket = $this->crear();

        $this->assertSame($esperado['id'], $ticket->tecnico_id);
        $this->assertTrue($ticket->asignaciones()->where('motivo', 'like', 'Asignación automática por menor carga, con %')->exists());
    }

    public function test_al_cambiar_la_categoria_pasa_al_especialista(): void
    {
        $ticket = $this->crear(['categoria_id' => $this->categoria('Aplicaciones')->id]);
        $this->assertSame($this->usuario('maria.pena@andesmarket.pe')->id, $ticket->tecnico_id);

        $this->editarCategoria($ticket, 'Infraestructura');

        $ticket->refresh();
        $kevin = $this->usuario('kevin.rojas@andesmarket.pe');
        $this->assertSame($kevin->id, $ticket->tecnico_id);
        $this->assertTrue($ticket->asignaciones()->where('motivo', 'like', 'Reasignación automática por especialidad en Infraestructura%')->exists());
        $this->get("/tickets/{$ticket->codigo}")->assertSee('Asignó el ticket a Kevin Rojas por especialidad en Infraestructura');
    }

    public function test_si_nadie_tiene_la_nueva_especialidad_se_queda_el_tecnico(): void
    {
        $ticket = $this->crear(['categoria_id' => $this->categoria('Aplicaciones')->id]);
        $this->editarCategoria($ticket, 'Redes');

        $this->assertSame($this->usuario('maria.pena@andesmarket.pe')->id, $ticket->fresh()->tecnico_id);
    }

    public function test_un_ticket_en_progreso_no_cambia_de_tecnico(): void
    {
        $ticket = Ticket::where('codigo', 'TKT-2026-00010')->firstOrFail(); // María Peña, en progreso
        $this->editarCategoria($ticket, 'Infraestructura');

        $this->assertSame($this->usuario('maria.pena@andesmarket.pe')->id, $ticket->fresh()->tecnico_id);
    }

    public function test_reasignar_recomienda_al_especialista_y_muestra_el_cargo(): void
    {
        $ticket = $this->crear(['categoria_id' => $this->categoria('Aplicaciones')->id]);
        $ticket->forceFill(['categoria_id' => $this->categoria('Infraestructura')->id])->save();

        $this->como('ana.torres@andesmarket.pe')->get("/tickets/{$ticket->codigo}/reasignar")->assertOk()
            ->assertSee('Te sugerimos al técnico de <b>Infraestructura</b>', false)
            ->assertSee('Técnico de infraestructura');
    }

    public function test_un_tecnico_nuevo_toma_los_tickets_que_esperaban_sin_tecnico(): void
    {
        // Horizonte solo tiene un técnico inactivo: el ticket queda sin asignar
        $valeria = $this->usuario('valeria.nunez@horizonte.edu.pe');
        $software = CategoriaTicket::where('organizacion_id', $valeria->organizacion_id)->where('nombre', 'Software')->firstOrFail();
        $this->como('valeria.nunez@horizonte.edu.pe')->ajax()->post('/tickets', [
            'titulo' => 'Instalación de Office en una computadora', 'descripcion' => 'Necesito instalar Office en la PC del laboratorio.',
            'tipo' => 'solicitud', 'impacto' => 'bajo', 'urgencia' => 'media', 'categoria_id' => $software->id,
        ])->assertOk();
        $ticket = Ticket::latest('id')->firstOrFail();
        $this->assertNull($ticket->tecnico_id);

        // Se crea un técnico de Software: toma el ticket solo
        $this->ajax()->post('/usuarios', [
            'nombre' => 'Sofía Reyes', 'email' => 'sofia.reyes@horizonte.edu.pe', 'rol' => 'TECNICO', 'cargo' => 'Software',
            'estado' => 'activo', 'password' => 'clave-segura-1', 'password_confirmation' => 'clave-segura-1',
        ])->assertOk();

        $ticket->refresh();
        $this->assertSame($this->usuario('sofia.reyes@horizonte.edu.pe')->id, $ticket->tecnico_id);
        $this->assertSame('asignado', $ticket->estado->value);
        $this->assertTrue($ticket->asignaciones()->whereNull('asignado_por_id')->where('motivo', 'like', 'Asignación automática por especialidad en Software%')->exists());
    }

    public function test_el_formulario_muestra_las_especialidades_para_un_tecnico(): void
    {
        $maria = $this->usuario('maria.pena@andesmarket.pe');
        $html = $this->como('rosa.villanueva@andesmarket.pe')->get("/usuarios/{$maria->id}/edit")->assertOk()
            ->assertSee('General (todas las categorías)')->getContent();
        $this->assertMatchesRegularExpression('/<option value="Aplicaciones"\s+selected>Aplicaciones<\/option>/', $html);

        $this->ajax()->put("/usuarios/{$maria->id}", [
            'nombre' => $maria->nombre, 'email' => $maria->email, 'rol' => 'TECNICO', 'cargo' => 'Bases de datos', 'estado' => 'activo',
        ])->assertOk();
        $this->assertSame('Bases de datos', $maria->fresh()->cargo);
    }
}
