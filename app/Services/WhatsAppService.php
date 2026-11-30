<?php

// Servicio central de mensajería con Meta WhatsApp Business Cloud API usando credenciales de Integraciones.

namespace App\Services;

use App\Models\Cotizacione;
use App\Models\EmpresaIntegracione;
use App\Models\Usuario;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    private const API_VERSION = 'v21.0';

    /** Bandera en memoria para evitar envíos duplicados cuando un flujo ya envió un WhatsApp personalizado. */
    private static int $profundidadSilencioObserver = 0;

    public static function estaSilenciadoParaObserver(): bool
    {
        return self::$profundidadSilencioObserver > 0;
    }

    /** Ejecuta una acción evitando que NotificacionObserver duplique el envío por WhatsApp. */
    public static function sinReenvioAutomatico(callable $callback): mixed
    {
        self::$profundidadSilencioObserver++;

        try {
            return $callback();
        } finally {
            self::$profundidadSilencioObserver = max(0, self::$profundidadSilencioObserver - 1);
        }
    }

    /** Obtiene la configuración activa de WhatsApp Business para una empresa. */
    public static function obtenerConfig(int $empresaId): array
    {
        $integracion = EmpresaIntegracione::where('empresa_id', $empresaId)
            ->where('proveedor', 'whatsapp')
            ->first();

        if (!$integracion || !$integracion->activo) {
            return [
                'activo' => false,
                'token' => null,
                'phone_number_id' => null,
                'waba_id' => null,
                'telefono' => null,
            ];
        }

        $cfg = is_array($integracion->configuracion_json) ? $integracion->configuracion_json : [];
        $token = trim((string) ($integracion->api_key ?? ''));
        $phoneNumberId = trim((string) ($cfg['phone_number_id'] ?? ''));

        return [
            'activo' => $token !== '' && $phoneNumberId !== '',
            'token' => $token !== '' ? $token : null,
            'phone_number_id' => $phoneNumberId !== '' ? $phoneNumberId : null,
            'waba_id' => trim((string) ($cfg['waba_id'] ?? '')) ?: null,
            'telefono' => trim((string) ($cfg['telefono'] ?? '')) ?: null,
            'template_name' => trim((string) ($cfg['template_name'] ?? '')) ?: null,
            'template_lang' => trim((string) ($cfg['template_lang'] ?? 'es_MX')) ?: 'es_MX',
        ];
    }

    /** Envía un mensaje de texto por WhatsApp (compatible con llamadas booleanas existentes). */
    public function enviarTexto(
        int $empresaId,
        ?string $telefonoDestino,
        string $mensaje,
        bool $previewUrl = true,
        ?string $nombreDestinatario = null
    ): bool {
        return $this->enviarTextoDetallado($empresaId, $telefonoDestino, $mensaje, $previewUrl, $nombreDestinatario)['ok'];
    }

    /** Envía un mensaje de texto (o plantilla aprobada si está configurada) y devuelve resultado detallado. */
    public function enviarTextoDetallado(
        int $empresaId,
        ?string $telefonoDestino,
        string $mensaje,
        bool $previewUrl = true,
        ?string $nombreDestinatario = null
    ): array {
        $telefono = $this->normalizarTelefono($telefonoDestino);
        if ($telefono === null) {
            return ['ok' => false, 'message_id' => null, 'error' => 'Número de teléfono destino inválido o vacío.'];
        }

        $config = self::obtenerConfig($empresaId);
        if (!$config['activo']) {
            return ['ok' => false, 'message_id' => null, 'error' => 'La integración de WhatsApp no está activa o falta Token / Phone Number ID.'];
        }

        if (!empty($config['template_name'])) {
            $nombreLimpio = $this->sanitizarParametroPlantilla($nombreDestinatario ?: 'Usuario', 60);
            $mensajeLimpio = $this->sanitizarParametroPlantilla($mensaje, 950);

            return $this->enviarPlantilla(
                $empresaId,
                $telefonoDestino,
                $config['template_name'],
                [$nombreLimpio, $mensajeLimpio],
                $config['template_lang']
            );
        }

        return $this->enviarPayload($empresaId, $config, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $telefono,
            'type' => 'text',
            'text' => [
                'preview_url' => $previewUrl,
                'body' => mb_substr(trim($mensaje), 0, 4096),
            ],
        ]);
    }

    /** Envía una plantilla aprobada por Meta (útil para iniciar conversaciones fuera de la ventana de 24 h). */
    public function enviarPlantilla(
        int $empresaId,
        ?string $telefonoDestino,
        string $nombrePlantilla,
        array $parametrosBody = [],
        string $idioma = 'es_MX'
    ): array {
        $telefono = $this->normalizarTelefono($telefonoDestino);
        if ($telefono === null) {
            return ['ok' => false, 'message_id' => null, 'error' => 'Número de teléfono destino inválido o vacío.'];
        }

        $config = self::obtenerConfig($empresaId);
        if (!$config['activo']) {
            return ['ok' => false, 'message_id' => null, 'error' => 'La integración de WhatsApp no está activa o incompleta.'];
        }

        $template = [
            'name' => $nombrePlantilla,
            'language' => ['code' => $idioma],
        ];

        if ($parametrosBody !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(
                    fn ($valor) => ['type' => 'text', 'text' => (string) $valor],
                    array_values($parametrosBody)
                ),
            ]];
        }

        return $this->enviarPayload($empresaId, $config, [
            'messaging_product' => 'whatsapp',
            'to' => $telefono,
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /** Sube un PDF a Meta Media API y lo envía como documento adjunto por WhatsApp (con fallback a texto). */
    public function enviarDocumentoPdf(
        int $empresaId,
        ?string $telefonoDestino,
        string $pdfBytes,
        string $nombreArchivo,
        string $caption = ''
    ): array {
        $telefono = $this->normalizarTelefono($telefonoDestino);
        if ($telefono === null) {
            return ['ok' => false, 'message_id' => null, 'error' => 'Número de teléfono destino inválido o vacío.'];
        }

        $config = self::obtenerConfig($empresaId);
        if (!$config['activo']) {
            return ['ok' => false, 'message_id' => null, 'error' => 'La integración de WhatsApp no está activa o incompleta.'];
        }

        try {
            $upload = Http::withToken($config['token'])
                ->timeout(25)
                ->attach('file', $pdfBytes, $nombreArchivo, ['Content-Type' => 'application/pdf'])
                ->post("https://graph.facebook.com/" . self::API_VERSION . "/{$config['phone_number_id']}/media", [
                    'messaging_product' => 'whatsapp',
                    'type' => 'application/pdf',
                ]);

            $mediaId = $upload->successful() ? (string) ($upload->json('id') ?? '') : '';

            if ($mediaId === '') {
                Log::warning('No se pudo subir PDF a WhatsApp Media API; se enviará resumen en texto', [
                    'empresa_id' => $empresaId,
                    'status' => $upload->status(),
                    'body' => $upload->json(),
                ]);

                return $caption !== ''
                    ? $this->enviarTextoDetallado($empresaId, $telefonoDestino, $caption)
                    : ['ok' => false, 'message_id' => null, 'error' => 'No se pudo subir el archivo PDF a Meta.'];
            }

            return $this->enviarPayload($empresaId, $config, [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $telefono,
                'type' => 'document',
                'document' => array_filter([
                    'id' => $mediaId,
                    'filename' => $nombreArchivo,
                    'caption' => $caption !== '' ? mb_substr(trim($caption), 0, 1024) : null,
                ]),
            ]);
        } catch (\Throwable $e) {
            Log::error('Excepción al enviar documento PDF por WhatsApp', [
                'empresa_id' => $empresaId,
                'error' => $e->getMessage(),
            ]);

            return $caption !== ''
                ? $this->enviarTextoDetallado($empresaId, $telefonoDestino, $caption)
                : ['ok' => false, 'message_id' => null, 'error' => $e->getMessage()];
        }
    }

    /** Resuelve el teléfono de un usuario (usuario → empleado → cliente) y le envía un mensaje. */
    public function enviarAUsuario(Usuario $usuario, string $mensaje, bool $previewUrl = true): array
    {
        $empresaId = (int) ($usuario->empresa_id ?: 0);
        if ($empresaId <= 0) {
            return ['ok' => false, 'message_id' => null, 'error' => 'El usuario no tiene empresa asociada.'];
        }

        $telefono = $this->telefonoDeUsuario($usuario);
        if ($telefono === null) {
            return ['ok' => false, 'message_id' => null, 'error' => 'El usuario no tiene teléfono registrado.'];
        }

        return $this->enviarTextoDetallado($empresaId, $telefono, $mensaje, $previewUrl, $usuario->name);
    }

    /** Envía un mensaje de prueba desde el panel de Integraciones para verificar la API. */
    public function probarConexion(int $empresaId, string $telefonoDestino): array
    {
        $mensaje = "SIGESGA: Prueba de conexión de WhatsApp Business exitosa (" . now()->format('d/m/Y H:i') . ").";

        return $this->enviarTextoDetallado($empresaId, $telefonoDestino, $mensaje, false);
    }

    /** Construye el enlace directo de Google Maps con la ruta exacta seleccionada en la cotización (waypoints + con/sin peajes). */
    public static function construirUrlRutaGoogleMaps(?Cotizacione $cotizacion): ?string
    {
        if (!$cotizacion) {
            return null;
        }

        $tieneCoordsOrigen = $cotizacion->origen_lat !== null && $cotizacion->origen_lng !== null;
        $tieneCoordsDestino = $cotizacion->destino_lat !== null && $cotizacion->destino_lng !== null;

        $origen = $tieneCoordsOrigen
            ? "{$cotizacion->origen_lat},{$cotizacion->origen_lng}"
            : trim((string) ($cotizacion->origen_direccion ?? ''));

        $destino = $tieneCoordsDestino
            ? "{$cotizacion->destino_lat},{$cotizacion->destino_lng}"
            : trim((string) ($cotizacion->destino_direccion ?? ''));

        if ($origen === '' || $destino === '') {
            return null;
        }

        $params = [
            'api' => '1',
            'origin' => $origen,
            'destination' => $destino,
            'travelmode' => 'driving',
        ];

        // Incluir hasta 3 puntos intermedios (waypoints) del polyline elegido para forzar exactamente la misma carretera/ruta
        if (!empty($cotizacion->ruta_polyline)) {
            $puntos = GoogleMapsService::decodificarPolyline((string) $cotizacion->ruta_polyline);
            $total = count($puntos);
            if ($total >= 6) {
                $indices = array_unique([
                    (int) floor($total * 0.25),
                    (int) floor($total * 0.50),
                    (int) floor($total * 0.75),
                ]);
                $waypoints = [];
                foreach ($indices as $idx) {
                    if (isset($puntos[$idx]['lat'], $puntos[$idx]['lng'])) {
                        $waypoints[] = round((float) $puntos[$idx]['lat'], 5) . ',' . round((float) $puntos[$idx]['lng'], 5);
                    }
                }
                if ($waypoints !== []) {
                    $params['waypoints'] = implode('|', $waypoints);
                }
            }
        }

        // Si la ruta elegida no tiene peajes, preconfigurar Google Maps evitando casetas
        if ((float) ($cotizacion->costo_aprox_casetas ?? 0) <= 0.0) {
            $params['avoid'] = 'tolls';
        }

        return 'https://www.google.com/maps/dir/?' . http_build_query($params);
    }

    /** Etiqueta legible de si la ruta seleccionada es con peajes o libre. */
    public static function etiquetaPeajesRuta(?Cotizacione $cotizacion): string
    {
        $casetas = (float) ($cotizacion?->costo_aprox_casetas ?? 0);
        if ($casetas > 0) {
            return 'Con peajes ($' . number_format($casetas, 2) . ' aprox.)';
        }

        return 'Sin peajes (Ruta libre)';
    }

    /** Obtiene el mejor número telefónico disponible para un usuario (perfil, empleado o cliente). */
    public function telefonoDeUsuario(?Usuario $usuario): ?string
    {
        if (!$usuario) {
            return null;
        }

        $telEmpleado = $usuario->relationLoaded('empleado') ? $usuario->empleado?->telefono : $usuario->empleado()->value('telefono');
        $telCliente = $usuario->relationLoaded('clientes') ? $usuario->clientes->first()?->telefono : $usuario->clientes()->value('telefono');

        $candidatos = $usuario->rol === 'operador'
            ? [$telEmpleado, $usuario->telefono, $telCliente]
            : [$usuario->telefono, $telEmpleado, $telCliente];

        foreach ($candidatos as $telefono) {
            if ($this->normalizarTelefono($telefono) !== null) {
                return (string) $telefono;
            }
        }

        return null;
    }

    public function normalizarTelefono(?string $telefono): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $telefono) ?? '';
        if (strlen($digitos) === 10) {
            // Asume México (+52) cuando son 10 dígitos nacionales
            return '52' . $digitos;
        }
        if (strlen($digitos) >= 11 && strlen($digitos) <= 15) {
            return $digitos;
        }

        return null;
    }

    /** Meta rechaza saltos de línea, tabuladores o >4 espacios consecutivos en parámetros de plantillas (#132018). */
    private function sanitizarParametroPlantilla(string $texto, int $maxLongitud): string
    {
        $limpio = preg_replace('/[\r\n\t]+/', ' · ', trim($texto)) ?? '';
        $limpio = preg_replace('/ {2,}/', ' ', $limpio) ?? '';
        $limpio = trim($limpio, " ·");

        return mb_substr($limpio !== '' ? $limpio : 'SIGESGA', 0, $maxLongitud);
    }

    private function enviarPayload(int $empresaId, array $config, array $payload): array
    {
        try {
            $response = Http::withToken($config['token'])
                ->acceptJson()
                ->timeout(15)
                ->post("https://graph.facebook.com/" . self::API_VERSION . "/{$config['phone_number_id']}/messages", $payload);

            if ($response->failed()) {
                $detalle = (string) ($response->json('error.message') ?? 'Error al comunicarse con Meta WhatsApp API.');
                Log::error('Error al enviar mensaje de WhatsApp', [
                    'empresa_id' => $empresaId,
                    'status' => $response->status(),
                    'error' => $detalle,
                    'body' => $response->json(),
                ]);

                return ['ok' => false, 'message_id' => null, 'error' => $detalle];
            }

            $messageId = (string) ($response->json('messages.0.id') ?? '') ?: null;

            return ['ok' => true, 'message_id' => $messageId, 'error' => null];
        } catch (\Throwable $e) {
            Log::error('Excepción al enviar mensaje de WhatsApp', [
                'empresa_id' => $empresaId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message_id' => null, 'error' => $e->getMessage()];
        }
    }
}
