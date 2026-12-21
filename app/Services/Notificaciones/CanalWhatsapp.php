<?php

namespace App\Services\Notificaciones;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Envío de WhatsApp. Driver en config('servicecloud.notificaciones.whatsapp'):
 *  - log: escribe el mensaje en el log (desarrollo y pruebas, sin costo).
 *  - waha: WAHA (compose.whatsapp.yaml), un número de WhatsApp vinculado por QR; gratis, no oficial.
 *  - meta: WhatsApp Cloud API de Meta (gratis con el número de prueba, hasta 5 destinatarios verificados).
 *  - twilio: API REST de Twilio (sandbox o número de WhatsApp Business aprobado por Meta).
 *  - desactivado: no envía.
 * Las credenciales viven solo en el .env del servidor (WAHA_API_KEY, META_WHATSAPP_TOKEN, TWILIO_AUTH_TOKEN…).
 */
class CanalWhatsapp
{
    public function driver(): string
    {
        return (string) config('servicecloud.notificaciones.whatsapp', 'log');
    }

    public function activo(): bool
    {
        return in_array($this->driver(), ['log', 'waha', 'meta', 'twilio'], true);
    }

    /**
     * "987 654 321" → "+51987654321"; "+1 415 523 8886" → "+14155238886". null si no parece un celular.
     */
    public static function normalizar(?string $telefono): ?string
    {
        if (blank($telefono)) {
            return null;
        }
        $digitos = preg_replace('/\D+/', '', $telefono);
        $prefijo = (string) config('servicecloud.notificaciones.prefijo_pais', '51');
        if (str_starts_with(trim($telefono), '+')) {
            $numero = $digitos;
        } elseif (strlen($digitos) === 9) {
            $numero = $prefijo.$digitos;           // celular peruano sin código de país
        } elseif (str_starts_with($digitos, '00')) {
            $numero = substr($digitos, 2);
        } else {
            $numero = $digitos;
        }

        return strlen($numero) >= 10 && strlen($numero) <= 15 ? '+'.$numero : null;
    }

    /** Datos del aviso que se pueden poner en las variables {{1}}, {{2}}… de una plantilla. */
    public const CAMPOS_PLANTILLA = ['titulo', 'mensaje', 'enlace', 'codigo', 'asunto', 'fecha', 'sistema'];

    /**
     * Variables de la plantilla según TWILIO_WHATSAPP_CONTENT_VARIABLES (p. ej. "asunto,fecha" → {{1}} asunto, {{2}} fecha).
     * Meta no admite saltos de línea, tabulaciones ni variables vacías.
     *
     * @return array<string, string>
     */
    public static function variablesPlantilla(string $campos, string $titulo, string $mensaje, string $enlace, ?string $codigo = null): array
    {
        $valores = [
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'enlace' => $enlace,
            'codigo' => $codigo ?: 'ServiceCloud AI',
            'asunto' => $codigo ? "{$codigo} · {$titulo}" : $titulo,
            'fecha' => now()->format('d/m/Y H:i'),
            'sistema' => 'ServiceCloud AI',
        ];
        $variables = [];
        foreach (array_values(array_filter(array_map('trim', explode(',', $campos)))) as $i => $campo) {
            if (! array_key_exists($campo, $valores)) {
                throw new RuntimeException("Campo '{$campo}' no válido en TWILIO_WHATSAPP_CONTENT_VARIABLES (usa: ".implode(', ', self::CAMPOS_PLANTILLA).').');
            }
            $texto = Str::limit(trim(preg_replace('/\s+/u', ' ', $valores[$campo])), 900);
            $variables[(string) ($i + 1)] = $texto !== '' ? $texto : '-';
        }

        return $variables;
    }

    /**
     * Envía el mensaje y devuelve el identificador del proveedor.
     *
     * @throws RuntimeException si el proveedor rechaza el envío
     */
    public function enviar(string $numero, string $titulo, string $mensaje, string $enlace, ?string $codigo = null): string
    {
        $texto = "*ServiceCloud AI* · {$titulo}\n{$mensaje}\n{$enlace}";

        if ($this->driver() === 'log') {
            Log::info('WhatsApp (driver log)', ['para' => $numero, 'texto' => $texto]);

            return 'log-'.substr(sha1($numero.$texto.microtime()), 0, 12);
        }

        if ($this->driver() === 'waha') {
            return $this->enviarPorWaha($numero, $texto);
        }

        if ($this->driver() === 'meta') {
            return $this->enviarPorMeta($numero, $texto, $titulo, $mensaje, $enlace, $codigo);
        }

        $sid = config('services.twilio.sid');
        $token = config('services.twilio.token');
        if (blank($sid) || blank($token)) {
            throw new RuntimeException('Faltan TWILIO_ACCOUNT_SID y TWILIO_AUTH_TOKEN en el .env.');
        }

        $datos = ['From' => 'whatsapp:'.config('services.twilio.whatsapp_desde'), 'To' => 'whatsapp:'.$numero];
        if ($plantilla = config('services.twilio.plantilla')) {
            // Fuera de la ventana de 24 h (y siempre en la cuenta de prueba de Twilio) solo se admiten plantillas aprobadas
            $datos['ContentSid'] = $plantilla;
            $variables = self::variablesPlantilla((string) config('services.twilio.plantilla_variables', 'titulo,mensaje,enlace'), $titulo, $mensaje, $enlace, $codigo);
            if ($variables) {
                $datos['ContentVariables'] = json_encode($variables, JSON_UNESCAPED_UNICODE);
            }
        } else {
            $datos['Body'] = $texto;
        }

        $respuesta = Http::asForm()->withBasicAuth($sid, $token)
            ->timeout((float) config('services.twilio.timeout', 10))
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", $datos);

        if ($respuesta->failed()) {
            throw new RuntimeException('Twilio '.$respuesta->status().': '.($respuesta->json('message') ?? 'error desconocido'));
        }

        return (string) $respuesta->json('sid');
    }

    /**
     * WAHA: confirma que el número tiene WhatsApp (y obtiene su chatId) y envía el texto completo.
     * La sesión debe estar en WORKING, es decir, con el número vinculado por QR.
     */
    private function enviarPorWaha(string $numero, string $texto): string
    {
        $clave = config('services.waha.clave');
        if (blank($clave)) {
            throw new RuntimeException('Falta WAHA_API_KEY en el .env.');
        }
        $sesion = (string) config('services.waha.sesion', 'default');
        $digitos = ltrim($numero, '+');
        $http = Http::baseUrl(rtrim((string) config('services.waha.url', 'http://waha:3000'), '/'))
            ->withHeaders(['X-Api-Key' => $clave])->acceptJson()
            ->timeout((float) config('services.waha.timeout', 15));

        $existe = $http->get('/api/contacts/check-exists', ['phone' => $digitos, 'session' => $sesion]);
        if ($existe->failed()) {
            throw new RuntimeException('WAHA '.$existe->status().': '.self::errorWaha($existe->json()));
        }
        if ($existe->json('numberExists') === false) {
            throw new RuntimeException("El número {$numero} no tiene WhatsApp.");
        }

        $respuesta = $http->post('/api/sendText', [
            'session' => $sesion,
            'chatId' => $existe->json('chatId') ?: "{$digitos}@c.us",
            'text' => $texto,
        ]);
        if ($respuesta->failed()) {
            throw new RuntimeException('WAHA '.$respuesta->status().': '.self::errorWaha($respuesta->json()));
        }

        $id = $respuesta->json('id');

        return (string) (is_array($id) ? ($id['_serialized'] ?? $id['id'] ?? 'waha') : ($id ?? $respuesta->json('key.id') ?? 'waha'));
    }

    private static function errorWaha(mixed $json): string
    {
        $error = is_array($json) ? ($json['error'] ?? $json['message'] ?? null) : null;
        $estado = is_array($json) && isset($json['status']) && is_string($json['status']) ? " (sesión {$json['status']})" : '';

        return (is_string($error) ? $error : 'error desconocido').$estado;
    }

    /**
     * WhatsApp Cloud API (graph.facebook.com). Con META_WHATSAPP_TEMPLATE se envía esa plantilla (sirve siempre);
     * sin ella, texto libre, que Meta solo entrega si el destinatario escribió al número en las últimas 24 h.
     */
    private function enviarPorMeta(string $numero, string $texto, string $titulo, string $mensaje, string $enlace, ?string $codigo): string
    {
        $token = config('services.whatsapp_meta.token');
        $telefonoId = config('services.whatsapp_meta.telefono_id');
        if (blank($token) || blank($telefonoId)) {
            throw new RuntimeException('Faltan META_WHATSAPP_TOKEN y META_WHATSAPP_PHONE_NUMBER_ID en el .env.');
        }

        $datos = ['messaging_product' => 'whatsapp', 'to' => ltrim($numero, '+')];
        if ($plantilla = config('services.whatsapp_meta.plantilla')) {
            $datos['type'] = 'template';
            $datos['template'] = ['name' => $plantilla, 'language' => ['code' => config('services.whatsapp_meta.idioma', 'es')]];
            $variables = self::variablesPlantilla((string) config('services.whatsapp_meta.plantilla_variables', ''), $titulo, $mensaje, $enlace, $codigo);
            if ($variables) {
                $datos['template']['components'] = [[
                    'type' => 'body',
                    'parameters' => array_map(fn ($valor) => ['type' => 'text', 'text' => $valor], array_values($variables)),
                ]];
            }
        } else {
            $datos['type'] = 'text';
            $datos['text'] = ['body' => $texto, 'preview_url' => true];
        }

        $version = config('services.whatsapp_meta.version', 'v25.0');
        $respuesta = Http::withToken($token)
            ->timeout((float) config('services.whatsapp_meta.timeout', 10))
            ->post("https://graph.facebook.com/{$version}/{$telefonoId}/messages", $datos);

        if ($respuesta->failed()) {
            throw new RuntimeException('Meta '.$respuesta->status().': '.($respuesta->json('error.message') ?? 'error desconocido'));
        }

        return (string) $respuesta->json('messages.0.id');
    }
}
