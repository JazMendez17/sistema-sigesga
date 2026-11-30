<?php

// Observer: replica automáticamente las notificaciones del sistema hacia WhatsApp Business cuando está activo.

namespace App\Observers;

use App\Models\Notificacione;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class NotificacionObserver
{
    public function created(Notificacione $notificacion): void
    {
        if (WhatsAppService::estaSilenciadoParaObserver()) {
            return;
        }

        if ($notificacion->canal !== 'sistema_push' || !$notificacion->usuario_id || !$notificacion->empresa_id) {
            return;
        }

        $config = WhatsAppService::obtenerConfig((int) $notificacion->empresa_id);
        if (!$config['activo']) {
            return;
        }

        $usuario = $notificacion->usuario()->with(['empleado', 'clientes'])->first();
        if (!$usuario) {
            return;
        }

        $whatsApp = app(WhatsAppService::class);
        $telefono = $whatsApp->telefonoDeUsuario($usuario);
        if ($telefono === null) {
            return;
        }

        // Evita duplicados si dos cuentas (ej. Super Admin y Admin) comparten el mismo número de WhatsApp
        $telNormalizado = preg_replace('/\D/', '', $telefono) ?: $telefono;
        $dedupKey = 'wa_dedup:' . $notificacion->empresa_id . ':' . $telNormalizado . ':' . md5(trim((string) $notificacion->mensaje));
        if (!Cache::add($dedupKey, true, 30)) {
            return;
        }

        try {
            $resultado = $whatsApp->enviarTextoDetallado(
                (int) $notificacion->empresa_id,
                $telefono,
                "SIGESGA: {$notificacion->mensaje}",
                true,
                $usuario->name
            );

            $notificacion->forceFill([
                'proveedor_mensaje_id' => $resultado['message_id'] ?? $notificacion->proveedor_mensaje_id,
                'intentos_envio' => (int) ($notificacion->intentos_envio ?? 0) + 1,
                'error_detalle' => $resultado['ok'] ? null : mb_substr((string) ($resultado['error'] ?? ''), 0, 500),
            ])->saveQuietly();
        } catch (\Throwable $e) {
            Log::error('Error en NotificacionObserver al enviar WhatsApp', [
                'notificacion_id' => $notificacion->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
