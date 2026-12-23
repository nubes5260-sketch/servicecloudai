<?php

namespace App\Services;

use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Models\CategoriaTicket;
use App\Models\ConfiguracionOrganizacion;
use App\Models\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Carga de trabajo de los técnicos de una organización.
 * Carga = tickets activos (abierto, asignado, en progreso, en espera); a igual cantidad,
 * pesa más quien tiene más tickets críticos o altos. La especialidad de un técnico es la categoría
 * que figura en su cargo (p. ej. «Técnico de infraestructura» → Infraestructura).
 */
class CargaTecnicos
{
    public const ESTADOS_ACTIVOS = [EstadoTicket::Abierto, EstadoTicket::Asignado, EstadoTicket::EnProgreso, EstadoTicket::EnEspera];

    public const MAXIMO_POR_DEFECTO = 8;

    /** Valor del campo Cargo para un técnico sin especialidad (atiende cualquier categoría). */
    public const GENERAL = 'General';

    /** @return Collection<int, array{id: int, nombre: string, iniciales: string, cargo: ?string, activos: int, urgentes: int, alta_carga: bool}> */
    public function de(int $organizacionId): Collection
    {
        $maximo = $this->configuracion($organizacionId)['maximo'];

        return Usuario::sinFiltroOrganizacion()
            ->where('organizacion_id', $organizacionId)->where('estado', 'activo')
            ->whereHas('roles', fn ($q) => $q->where('codigo', Rol::Tecnico->value))
            ->withCount([
                'ticketsAsignados as activos' => fn ($q) => $q->withoutGlobalScopes()->whereIn('estado', self::ESTADOS_ACTIVOS),
                'ticketsAsignados as urgentes' => fn ($q) => $q->withoutGlobalScopes()->whereIn('estado', self::ESTADOS_ACTIVOS)
                    ->whereIn('prioridad', [Prioridad::Critica, Prioridad::Alta]),
            ])
            ->orderBy('nombre')
            ->get()
            ->map(fn (Usuario $u) => [
                'id' => $u->id, 'nombre' => $u->nombre, 'iniciales' => $u->iniciales(), 'cargo' => $u->cargo,
                'activos' => (int) $u->activos, 'urgentes' => (int) $u->urgentes,
                'alta_carga' => (int) $u->activos >= $maximo,
            ])
            ->values();
    }

    /**
     * Técnico con menor carga (opcionalmente excluyendo al actual). Si se indica la categoría del ticket,
     * se busca primero entre los técnicos con esa especialidad en su cargo; si no hay ninguno, entre todos.
     * El resultado incluye 'especialidad': el nombre de la categoría si se eligió por especialidad, o null.
     */
    public function elegir(int $organizacionId, ?int $excluir = null, ?int $categoriaId = null): ?array
    {
        $candidatos = $this->de($organizacionId)->reject(fn ($t) => $t['id'] === $excluir);
        $categoria = $categoriaId
            ? CategoriaTicket::sinFiltroOrganizacion()->where('organizacion_id', $organizacionId)->whereKey($categoriaId)->value('nombre')
            : null;
        $especialistas = $categoria ? $candidatos->filter(fn ($t) => self::coincide($t['cargo'], $categoria)) : collect();

        $elegido = ($especialistas->isNotEmpty() ? $especialistas : $candidatos)
            ->sortBy([['activos', 'asc'], ['urgentes', 'asc'], ['nombre', 'asc']])
            ->first();

        return $elegido ? $elegido + ['especialidad' => $especialistas->isNotEmpty() ? $categoria : null] : null;
    }

    /**
     * ¿El cargo del técnico corresponde a la categoría? Se busca el nombre de la categoría dentro del cargo,
     * sin distinguir mayúsculas ni tildes: «Técnico de infraestructura» atiende «Infraestructura».
     * «General» o un cargo vacío no es especialidad de ninguna categoría.
     */
    public static function coincide(?string $cargo, string $categoria): bool
    {
        $normalizar = fn (string $texto) => Str::lower(Str::ascii(trim($texto)));
        $cargo = $normalizar((string) $cargo);

        return $cargo !== '' && $categoria !== '' && str_contains($cargo, $normalizar($categoria));
    }

    /** Categoría (de las indicadas) que corresponde al cargo, para preseleccionarla en el formulario. */
    public static function especialidadDe(?string $cargo, iterable $categorias): ?string
    {
        foreach ($categorias as $categoria) {
            if (self::coincide($cargo, $categoria)) {
                return $categoria;
            }
        }

        return null;
    }

    /** @return array{automatica: bool, maximo: int} */
    public function configuracion(int $organizacionId): array
    {
        $config = ConfiguracionOrganizacion::find($organizacionId)?->configuracion ?? [];

        return [
            'automatica' => (bool) ($config['asignacion_automatica'] ?? true),
            'maximo' => (int) ($config['carga_maxima'] ?? self::MAXIMO_POR_DEFECTO),
        ];
    }
}
