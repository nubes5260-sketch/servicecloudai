<?php

namespace App\Support;

/**
 * Catálogo comercial de ServiceCloud AI: precios (S/ sin IGV, tarifa plana por organización),
 * límites y funciones de cada plan. Es la fuente única: la migración de suscripciones y el
 * PlataformaSeeder copian precios y límites a planes_saas; las funciones se consultan aquí.
 * Análisis de precios: docs/PLANES-Y-PRECIOS.md.
 */
final class CatalogoPlanes
{
    public const MONEDA = 'PEN';

    public const IGV = 0.18;

    public const DIAS_PRUEBA = 14;

    /** El pago anual cobra 10 meses (2 meses gratis, ~17 % de descuento). */
    public const MESES_COBRADOS_ANUAL = 10;

    /** Funciones que dependen del plan. */
    public const IA_AVANZADA = 'ia_avanzada';   // panel IA del ticket, RAG, asistente y análisis de logs

    public const REPORTES = 'reportes';

    public const API = 'api';

    public const LLM = 'llm';                   // redacción del asistente con un LLM (Claude)

    public const PLANES = [
        'Starter' => [
            'precio' => 149,
            'usuarios' => 25,
            'activos' => 100,
            'tickets' => 500,
            'respuestas_llm' => 0,
            'sla' => 'Bronze',
            'soporte' => 'Correo, respuesta en 48 h hábiles',
            'para' => 'Equipos de TI pequeños que ordenan su mesa de ayuda',
            'funciones' => [],
            'caracteristicas' => [
                'Mesa de ayuda con SLA y portal del usuario',
                'Clasificación automática de tickets con IA',
                'Incidencias, problemas y solicitudes',
                'Base de conocimiento',
                'Asignación automática por carga',
            ],
        ],
        'Business' => [
            'precio' => 449,
            'usuarios' => 150,
            'activos' => 1000,
            'tickets' => 5000,
            'respuestas_llm' => 0,
            'sla' => 'Silver',
            'soporte' => 'Correo y chat, lunes a viernes',
            'para' => 'Empresas medianas que quieren resolver más rápido con IA',
            'funciones' => [self::IA_AVANZADA, self::REPORTES, self::API],
            'caracteristicas' => [
                'Todo lo de Starter',
                'Sugerencias de solución con RAG en cada ticket',
                'Asistente IA y análisis de logs',
                'Reportes operativos y exportación CSV',
                'API REST para integraciones',
            ],
        ],
        'Enterprise' => [
            'precio' => 1190,
            'usuarios' => null,
            'activos' => null,
            'tickets' => null,
            'respuestas_llm' => 1000,
            'sla' => 'Gold',
            'soporte' => 'Prioritario 24x7',
            'para' => 'Organizaciones con operación crítica y varios equipos',
            'funciones' => [self::IA_AVANZADA, self::REPORTES, self::API, self::LLM],
            'caracteristicas' => [
                'Todo lo de Business',
                'Usuarios, activos y tickets ilimitados',
                'Asistente con IA generativa (1 000 respuestas al mes)',
                'Política SLA Gold por defecto',
                'Soporte prioritario 24x7',
            ],
        ],
    ];

    public static function existe(?string $plan): bool
    {
        return isset(self::PLANES[$plan]);
    }

    /** Clave de URL del plan ("business") → nombre ("Business"). */
    public static function nombreDesdeClave(?string $clave): ?string
    {
        foreach (array_keys(self::PLANES) as $nombre) {
            if (strtolower($nombre) === strtolower((string) $clave)) {
                return $nombre;
            }
        }

        return null;
    }

    public static function datos(?string $plan): array
    {
        return self::PLANES[$plan] ?? self::PLANES['Business'];
    }

    /** Un plan desconocido (creado a mano por el Admin SaaS) recibe las funciones de Business. */
    public static function permite(?string $plan, string $funcion): bool
    {
        return in_array($funcion, self::datos($plan)['funciones'], true);
    }

    /** Precio sin IGV del ciclo elegido. */
    public static function precio(?string $plan, string $ciclo): float
    {
        $mensual = (float) self::datos($plan)['precio'];

        return $ciclo === 'anual' ? $mensual * self::MESES_COBRADOS_ANUAL : $mensual;
    }

    /** @return array{subtotal: float, igv: float, total: float} */
    public static function importes(float $subtotal): array
    {
        $igv = round($subtotal * self::IGV, 2);

        return ['subtotal' => round($subtotal, 2), 'igv' => $igv, 'total' => round($subtotal + $igv, 2)];
    }
}
