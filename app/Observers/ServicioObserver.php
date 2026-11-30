<?php

namespace App\Observers;

use App\Models\Notificacione;
use App\Models\Servicio;
use App\Models\Usuario;
use App\Services\WhatsAppService;

// Observer: Notificaciones personalizadas por rol en cada evento del servicio
class ServicioObserver
{
    private const ROLES_GESTION = ['superadmin', 'admin', 'cotizador'];

    protected function actor(): string
    {
        return auth()->user()?->name ?? 'Sistema';
    }

    public function created(Servicio $servicio): void
    {
        $folio = $this->folio($servicio);
        $folioCot = $servicio->cotizacion?->folio ?? $folio;
        $cliente = $servicio->cotizacion?->cliente;
        $clienteNombre = $cliente?->nombre ?? 'Cliente';
        $clienteUsuarioId = $cliente?->usuario_id;
        $operadorId = $servicio->operador?->empleado?->usuario?->id;
        $operadorNombre = $servicio->operador?->empleado?->nombre ?? 'Operador asignado';
        $unidad = $servicio->unidad?->placas ?? 'Pendiente';
        $origen = $servicio->cotizacion?->origen_direccion ?? '—';
        $actor = $this->actor();

        if ($servicio->estado === 'asignado') {
            $this->notificar($servicio, $clienteUsuarioId,
                "Tu cotización {$folioCot} fue aprobada (Servicio {$folio}). Chofer: {$operadorNombre} | Unidad: {$unidad}.");
            WhatsAppService::sinReenvioAutomatico(function () use ($servicio, $operadorId, $folio, $origen): void {
                $this->notificar($servicio, $operadorId,
                    "Nuevo servicio asignado: {$folio}. Origen: {$origen}. Toca para ver la ruta.");
            });
            $this->enviarRutaAsignadaOperadorWhatsApp($servicio, $folio, $unidad);
            $this->notificarRoles($servicio, self::ROLES_GESTION,
                "{$actor} asignó al operador {$operadorNombre} (Unidad: {$unidad}) al servicio {$folio}.");
        } else {
            $this->notificar($servicio, $clienteUsuarioId,
                "Se ha registrado tu solicitud de servicio {$folio}. Está en revisión y espera de aprobación.");
            $this->notificarRoles($servicio, self::ROLES_GESTION,
                "{$actor} registró la solicitud de servicio {$folio} del cliente {$clienteNombre}. Pendiente de revisión.");
        }
    }

    public function updated(Servicio $servicio): void
    {
        $cambioEstado = $servicio->isDirty('estado');
        $cambioOperador = $servicio->isDirty('operador_id') && $servicio->estado === 'asignado';

        if (!$cambioEstado && !$cambioOperador) {
            return;
        }

        $folio = $this->folio($servicio);
        $folioCot = $servicio->cotizacion?->folio ?? $folio;
        $estado = $servicio->estado;
        $clienteUsuarioId = $servicio->cotizacion?->cliente?->usuario_id;
        $operadorId = $servicio->operador?->empleado?->usuario?->id;
        $operadorNombre = $servicio->operador?->empleado?->nombre ?? 'Operador';
        $unidad = $servicio->unidad?->placas ?? 'N/A';
        $kms = $servicio->kms_termino_servicio ?? '—';
        $actor = $this->actor();

        if (!$cambioEstado && $cambioOperador) {
            $this->enviarRutaAsignadaOperadorWhatsApp($servicio, $folio, $unidad);
            return;
        }

        match ($estado) {
            'asignado' => $this->notificarAsignacion($servicio, $folio, $folioCot, $operadorNombre, $unidad, $clienteUsuarioId, $operadorId),
            'inicio_servicio' => $this->notificarFase($servicio, $clienteUsuarioId,
                'El operador va en camino a la ubicación de origen.',
                "{$actor} - El operador {$operadorNombre} inició el servicio {$folio} (En camino al origen)."),
            'en_sitio_origen' => $this->notificarFase($servicio, $clienteUsuarioId,
                'El operador ha llegado a la ubicación de origen.',
                "{$actor} - El operador {$operadorNombre} reportó llegada al origen en el servicio {$folio}."),
            'salida_destino' => $this->notificarFase($servicio, $clienteUsuarioId,
                'La grúa va en tránsito con tu vehículo hacia la dirección de destino.',
                "{$actor} - El operador {$operadorNombre} inició traslado hacia el destino en el servicio {$folio}."),
            'en_destino' => $this->notificarFase($servicio, $clienteUsuarioId,
                'Tu vehículo ha llegado a la dirección de destino.',
                "{$actor} - El operador {$operadorNombre} reportó llegada al destino en el servicio {$folio}."),
            'solicitud_cancelacion' => $this->notificarRoles($servicio, self::ROLES_GESTION,
                "{$actor} solicitó la cancelación del servicio {$folio}. Pendiente de autorización."),
            'finalizado' => $this->notificarFinalizado($servicio, $folio, $operadorNombre, $kms, $clienteUsuarioId, $operadorId),
            'cancelado' => $this->notificarCancelacion($servicio, $folio, $clienteUsuarioId, $operadorId),
            default => null,
        };
    }

    protected function notificarAsignacion($s, $folio, $folioCot, $opNombre, $unidad, $clienteId, $operadorId): void
    {
        $actor = $this->actor();
        $this->notificar($s, $clienteId, "Tu cotización {$folioCot} fue aprobada (Servicio {$folio}). Chofer: {$opNombre} | Unidad: {$unidad}.");
        WhatsAppService::sinReenvioAutomatico(function () use ($s, $operadorId, $folio, $unidad): void {
            $this->notificar($s, $operadorId, "Nuevo servicio asignado: {$folio}. Unidad: {$unidad}. Toca para ver la ruta.");
        });
        $this->enviarRutaAsignadaOperadorWhatsApp($s, $folio, $unidad);
        $this->notificarRoles($s, self::ROLES_GESTION, "{$actor} asignó al operador {$opNombre} (Unidad: {$unidad}) al servicio {$folio}.");
    }

    /** Envía al operador por WhatsApp el detalle del servicio asignado con la ruta exacta seleccionada por el cliente. */
    protected function enviarRutaAsignadaOperadorWhatsApp(Servicio $servicio, string $folio, string $unidad): void
    {
        $servicio->loadMissing(['cotizacion.cliente.usuario', 'operador.empleado.usuario', 'unidad']);
        $empleado = $servicio->operador?->empleado;
        $telefonoOperador = $empleado?->telefono ?: $empleado?->usuario?->telefono;
        if (empty($telefonoOperador)) {
            return;
        }

        $cotizacion = $servicio->cotizacion;
        $clienteNombre = $cotizacion?->cliente?->nombre ?? 'Cliente';
        $clienteTel = $cotizacion?->cliente?->telefono ?: $cotizacion?->cliente?->usuario?->telefono;
        $origen = $cotizacion?->origen_direccion ?: 'Sin dirección de origen';
        $destino = $cotizacion?->destino_direccion ?: 'Sin dirección de destino';
        $distancia = $cotizacion?->distancia_km ? number_format((float) $cotizacion->distancia_km, 1) . ' km' : null;
        $tiempo = $cotizacion?->tiempo_estimado_minutos ? $cotizacion->tiempo_estimado_minutos . ' min' : null;
        $etiquetaPeajes = WhatsAppService::etiquetaPeajesRuta($cotizacion);
        $urlMapa = WhatsAppService::construirUrlRutaGoogleMaps($cotizacion);
        $urlPanel = url('/panel/servicios/' . $servicio->id);

        $lineas = [
            "SIGESGA - *Nuevo servicio asignado: {$folio}*",
            "Unidad: {$unidad}",
            "Cliente: {$clienteNombre}" . ($clienteTel ? " ({$clienteTel})" : ''),
            "Origen: {$origen}",
            "Destino: {$destino}",
            "Tipo de ruta: {$etiquetaPeajes}",
        ];

        if ($distancia || $tiempo) {
            $lineas[] = 'Recorrido estimado: ' . implode(' · ', array_filter([$distancia, $tiempo]));
        }
        if ($urlMapa) {
            $lineas[] = "Abrir ruta en Google Maps:\n{$urlMapa}";
        }
        $lineas[] = "Ver detalle en SIGESGA:\n{$urlPanel}";

        app(WhatsAppService::class)->enviarTexto(
            (int) $servicio->empresa_id,
            $telefonoOperador,
            implode("\n", $lineas),
            true,
            $empleado?->nombre ?: 'Operador'
        );
    }

    protected function notificarFase($s, $clienteId, string $msgCliente, string $msgAdmin): void
    {
        $this->notificar($s, $clienteId, $msgCliente);
        $this->notificarRoles($s, self::ROLES_GESTION, $msgAdmin);
    }

    protected function notificarCancelacion($s, $folio, $clienteId, $operadorId): void
    {
        $mensaje = "El servicio {$folio} fue cancelado.";
        $this->notificar($s, $clienteId, $mensaje);
        $this->notificar($s, $operadorId, $mensaje);
        $this->notificarRoles($s, self::ROLES_GESTION, "{$this->actor()} canceló el servicio {$folio}.");
    }

    protected function notificarFinalizado($s, $folio, $opNombre, $kms, $clienteId, $operadorId): void
    {
        $urlEvaluacion = \Illuminate\Support\Facades\URL::signedRoute('evaluar.publico', ['id' => $s->id]);
        $this->notificar($s, $clienteId,
            "El servicio {$folio} ha sido finalizado. Evalúa nuestra atención: {$urlEvaluacion}");
        $this->notificar($s, $operadorId,
            "Servicio {$folio} concluido con éxito.");
        $this->notificarRoles($s, self::ROLES_GESTION,
            "{$this->actor()} - El operador {$opNombre} finalizó el servicio {$folio}. Odómetro: {$kms} km.");
    }

    protected function notificar(Servicio $s, ?int $usuarioId, string $mensaje): void
    {
        if (!$usuarioId) {
            return;
        }
        Notificacione::create([
            'empresa_id' => $s->empresa_id,
            'usuario_id' => $usuarioId,
            'mensaje' => $mensaje,
            'canal' => 'sistema_push',
            'estado' => 'pendiente',
        ]);
    }

    protected function notificarRoles(Servicio $s, array $roles, string $mensaje): void
    {
        $ids = Usuario::where('empresa_id', $s->empresa_id)
            ->whereIn('rol', $roles)
            ->where('id', '!=', auth()->id())
            ->pluck('id');
        foreach ($ids as $uid) {
            $this->notificar($s, $uid, $mensaje);
        }
    }

    protected function folio(Servicio $s): string
    {
        return 'SVC-' . str_pad((string) $s->id, 5, '0', STR_PAD_LEFT);
    }
}
