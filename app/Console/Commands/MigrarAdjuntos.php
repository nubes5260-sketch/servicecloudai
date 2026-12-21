<?php

namespace App\Console\Commands;

use App\Models\TicketAdjunto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copia los adjuntos de tickets de un disco a otro (p. ej. del volumen local del servidor a Cloudflare R2).
 * No borra nada del origen y se puede repetir: salta los archivos que ya están en el destino con el mismo tamaño.
 * Después de copiar, cambiar ADJUNTOS_DISK al disco de destino.
 */
class MigrarAdjuntos extends Command
{
    protected $signature = 'adjuntos:migrar
        {--desde=local : disco de origen (config/filesystems.php)}
        {--hacia=s3 : disco de destino}
        {--simular : solo informa lo que copiaría}';

    protected $description = 'Copia los adjuntos de tickets de un disco a otro (local → R2/S3) sin borrar el origen';

    public function handle(): int
    {
        [$desde, $hacia] = [(string) $this->option('desde'), (string) $this->option('hacia')];
        if ($desde === $hacia) {
            $this->error('El disco de origen y el de destino son el mismo.');

            return self::FAILURE;
        }

        try {
            [$origen, $destino] = [Storage::disk($desde), Storage::disk($hacia)];
        } catch (Throwable $e) {
            $this->error("Disco no válido: {$e->getMessage()}");

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');
        $cuenta = ['copiados' => 0, 'ya_estaban' => 0, 'faltan_en_origen' => 0, 'errores' => 0];
        $this->line("Copiando adjuntos de <info>{$desde}</info> a <info>{$hacia}</info>".($simular ? ' (simulación)' : '').'...');

        TicketAdjunto::query()->orderBy('id')->chunkById(200, function ($adjuntos) use ($origen, $destino, $simular, &$cuenta) {
            foreach ($adjuntos as $adjunto) {
                $ruta = $adjunto->ruta_storage;
                try {
                    if (! $origen->exists($ruta)) {
                        $cuenta['faltan_en_origen']++;
                        $this->warn("  Falta en el origen: {$ruta} (adjunto {$adjunto->id})");

                        continue;
                    }
                    if ($destino->exists($ruta) && $destino->size($ruta) === $origen->size($ruta)) {
                        $cuenta['ya_estaban']++;

                        continue;
                    }
                    if (! $simular) {
                        $flujo = $origen->readStream($ruta);
                        $ok = $destino->writeStream($ruta, $flujo, ['ContentType' => $adjunto->mime_type ?: 'application/octet-stream']);
                        if (is_resource($flujo)) {
                            fclose($flujo);
                        }
                        if (! $ok) {
                            throw new \RuntimeException('el disco de destino rechazó la escritura');
                        }
                    }
                    $cuenta['copiados']++;
                } catch (Throwable $e) {
                    $cuenta['errores']++;
                    $this->error("  Error con {$ruta}: {$e->getMessage()}");
                }
            }
        });

        $this->table(['Copiados', 'Ya estaban', 'Faltan en el origen', 'Errores'], [array_values($cuenta)]);
        if ($cuenta['errores'] === 0 && ! $simular) {
            $this->info("Listo. Ahora usa ADJUNTOS_DISK={$this->option('hacia')} en la configuración del servidor.");
        }

        return $cuenta['errores'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
