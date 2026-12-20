<?php

namespace App\Services\Microservicios;

use RuntimeException;

/** Un microservicio no está configurado o no respondió: la UI muestra un aviso y el Core sigue funcionando. */
class MicroservicioNoDisponible extends RuntimeException {}
