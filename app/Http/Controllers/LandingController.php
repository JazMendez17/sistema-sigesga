<?php

namespace App\Http\Controllers;

use App\Models\Contacto;
use App\Models\Empresa;
use App\Models\Notificacione;
use App\Models\Servicio;
use App\Models\Usuario;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LandingController extends Controller
{
    public function index()
    {
        $empresa = Empresa::first();
        $redesSociales = $empresa
            ? $empresa->empresaAccesosRapidos()
                ->where('activo', true)
                ->orderBy('orden')
                ->get()
                ->map(fn ($red) => [
                    'titulo' => $red->titulo,
                    'descripcion' => $red->descripcion,
                    'link' => $red->link,
                    'imagen' => $red->imagen,
                    'icono' => $red->icono,
                ])
            : [];
        $servicios = $empresa
            ? $empresa->empresaServicios()
                ->where('activo', true)
                ->orderBy('orden')
                ->get()
                ->map(fn ($servicio) => [
                    'id' => $servicio->id,
                    'tipo' => $servicio->tipo,
                    'descripcion' => $servicio->descripcion,
                    'foto' => $servicio->foto,
                    'color' => $servicio->color ?: ($empresa->color_primario ?: '#4F46E5'),
                ])
            : [];
        $nosotros = $empresa?->empresaNosotros
            ? [
                'quienes_somos' => $empresa->empresaNosotros->quienes_somos,
                'mision' => $empresa->empresaNosotros->mision,
                'vision' => $empresa->empresaNosotros->vision,
            ]
            : null;
        $valores = $empresa
            ? $empresa->empresaValores()
                ->orderBy('orden')
                ->get()
                ->map(fn ($v) => [
                    'valor' => $v->valor,
                    'descripcion' => $v->descripcion,
                ])
            : [];

        return Inertia::render('Landing/Index', [
            'redesSociales' => $redesSociales,
            'servicios' => $servicios,
            'nosotros' => $nosotros,
            'valores' => $valores,
        ]);
    }

    public function solicitar()
    {
        $empresa = Empresa::first();
        $tiposServicio = $empresa
            ? \App\Models\CatalogoServicio::where('empresa_id', $empresa->id)
                ->where('activo', true)
                ->orderBy('nombre')
                ->pluck('nombre')
                ->values()
            : collect();

        return Inertia::render('Landing/SolicitarServicio', [
            'tiposServicio' => $tiposServicio,
            'empresaContacto' => [
                'nombre' => $empresa?->nombre ?? 'SIGESGA',
                'telefono' => $empresa?->telefono ?? null,
                'email' => $empresa?->email_contacto ?? null,
            ],
        ]);
    }

    public function solicitarStore(Request $request)
    {
        $validated = $request->validate([
            'nombre' => 'required|string|max:150',
            'telefono' => 'required|string|max:20',
            'email' => 'nullable|email|max:150',
            'tipo_servicio' => 'required|string|max:255',
            'urgencia' => 'nullable|string|max:60',
            'vehiculo_marca_modelo' => 'required|string|max:150',
            'vehiculo_anio_color' => 'nullable|string|max:80',
            'vehiculo_placas' => 'nullable|string|max:30',
            'condicion_vehiculo' => 'nullable|string|max:100',
            'aseguradora' => 'nullable|string|max:120',
            'ubicacion' => 'required|string|max:300',
            'destino' => 'nullable|string|max:300',
            'descripcion' => 'nullable|string|max:1000',
            'acepta_terminos' => 'accepted',
        ], [
            'nombre.required' => 'Ingresa tu nombre completo.',
            'telefono.required' => 'Ingresa un teléfono o WhatsApp de contacto.',
            'vehiculo_marca_modelo.required' => 'Indica la marca y modelo de tu vehículo.',
            'ubicacion.required' => 'Indica la ubicación donde se encuentra el vehículo.',
            'tipo_servicio.required' => 'Selecciona el tipo de servicio que necesitas.',
            'acepta_terminos.accepted' => 'Debes aceptar el aviso de privacidad y los términos del servicio.',
        ]);

        $lineas = [
            '[SOLICITUD WEB DE SERVICIO]',
            'Solicitante: ' . $validated['nombre'],
            'Teléfono / WhatsApp: ' . $validated['telefono'],
            'Servicio: ' . $validated['tipo_servicio'],
            'Urgencia: ' . ($validated['urgencia'] ?? 'Inmediata'),
            'Vehículo: ' . $validated['vehiculo_marca_modelo']
                . (!empty($validated['vehiculo_anio_color']) ? ' (' . $validated['vehiculo_anio_color'] . ')' : '')
                . (!empty($validated['vehiculo_placas']) ? ' · Placas: ' . strtoupper($validated['vehiculo_placas']) : ''),
            'Condición: ' . ($validated['condicion_vehiculo'] ?? 'No especificada'),
            'Aseguradora: ' . (!empty($validated['aseguradora']) ? $validated['aseguradora'] : 'Particular'),
            'Origen: ' . $validated['ubicacion'],
        ];
        if (!empty($validated['destino'])) {
            $lineas[] = 'Destino: ' . $validated['destino'];
        }
        if (!empty($validated['descripcion'])) {
            $lineas[] = 'Detalles: ' . $validated['descripcion'];
        }

        Contacto::create([
            'nombre' => $validated['nombre'],
            'email' => ($validated['email'] ?? null) ?: 'solicitud@sigesga.com',
            'mensaje' => implode("\n", $lineas),
        ]);

        $empresa = Empresa::first();
        if ($empresa) {
            $destinatarios = Usuario::where('empresa_id', $empresa->id)
                ->whereIn('rol', ['superadmin', 'admin', 'cotizador'])
                ->pluck('id');

            foreach ($destinatarios as $uid) {
                Notificacione::create([
                    'empresa_id' => $empresa->id,
                    'usuario_id' => $uid,
                    'mensaje' => "Nueva solicitud web ({$validated['tipo_servicio']}) de {$validated['nombre']} ({$validated['telefono']}) · Vehículo: {$validated['vehiculo_marca_modelo']} · Origen: {$validated['ubicacion']}.",
                    'canal' => 'sistema_push',
                    'estado' => 'pendiente',
                ]);
            }

            app(\App\Services\WhatsAppService::class)->enviarTexto(
                (int) $empresa->id,
                $validated['telefono'],
                "SIGESGA: Recibimos tu solicitud de {$validated['tipo_servicio']} para {$validated['vehiculo_marca_modelo']} en {$validated['ubicacion']}. Un asesor se comunicará contigo a la brevedad.",
                false,
                $validated['nombre']
            );
        }

        return redirect()->route('solicitar')->with('success', '¡Solicitud recibida! Nuestro equipo ya fue notificado y se pondrá en contacto contigo a la brevedad.');
    }

    public function rastrear(Request $request)
    {
        $folio = strtoupper(trim((string) $request->query('folio', '')));
        $resultado = null;

        if ($folio !== '') {
            $servicio = null;
            if (preg_match('/^SVC-0*(\d+)$/i', $folio, $m)) {
                $servicio = Servicio::with(['cotizacion.tipoServicio', 'bitacoraTiemposServicio'])->find((int) $m[1]);
            } else {
                $servicio = Servicio::with(['cotizacion.tipoServicio', 'bitacoraTiemposServicio'])
                    ->whereHas('cotizacion', fn ($q) => $q->where('folio', $folio))
                    ->first();
            }

            if ($servicio) {
                $fmtHora = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y H:i') : null;
                // Solo exponer estado operativo (sin PII del cliente ni del operador)
                $resultado = [
                    'folio' => 'SVC-' . str_pad((string) $servicio->id, 5, '0', STR_PAD_LEFT),
                    'cotizacion_folio' => $servicio->cotizacion?->folio,
                    'tipo_servicio' => $servicio->cotizacion?->tipoServicio?->nombre ?? 'Asistencia vial',
                    'estado' => $servicio->estado,
                    'estatus' => $servicio->estado,
                    'fecha' => $servicio->created_at?->format('d/m/Y H:i'),
                    'bitacora' => $servicio->bitacoraTiemposServicio ? [
                        'asignado' => $fmtHora($servicio->bitacoraTiemposServicio->hora_asignado),
                        'inicio' => $fmtHora($servicio->bitacoraTiemposServicio->hora_inicio_servicio),
                        'en_sitio' => $fmtHora($servicio->bitacoraTiemposServicio->hora_en_sitio_origen),
                        'llegada_origen' => $fmtHora($servicio->bitacoraTiemposServicio->hora_en_sitio_origen),
                        'en_destino' => $fmtHora($servicio->bitacoraTiemposServicio->hora_en_destino),
                        'finalizado' => $fmtHora($servicio->bitacoraTiemposServicio->hora_finalizado),
                    ] : null,
                ];
            } else {
                $cotizacion = \App\Models\Cotizacione::with('tipoServicio')
                    ->where('folio', $folio)
                    ->first();

                if ($cotizacion) {
                    $resultado = [
                        'folio' => $cotizacion->folio,
                        'cotizacion_folio' => $cotizacion->folio,
                        'tipo_servicio' => $cotizacion->tipoServicio?->nombre ?? 'Asistencia vial',
                        'estado' => $cotizacion->estatus ?? 'pendiente',
                        'estatus' => $cotizacion->estatus ?? 'pendiente',
                        'fecha' => $cotizacion->created_at?->format('d/m/Y H:i'),
                        'bitacora' => null,
                    ];
                }
            }
        }

        return Inertia::render('Landing/RastrearServicio', [
            'folio' => $folio,
            'folioBuscado' => $folio,
            'buscado' => $folio !== '',
            'resultado' => $resultado,
        ]);
    }

    public function evaluarPublico(Request $request, int $id)
    {
        $servicio = Servicio::with(['cotizacion.cliente', 'cotizacion.tipoServicio', 'calificacionesServicio'])
            ->where('estado', 'finalizado')
            ->findOrFail($id);

        return Inertia::render('Panel/EvaluarServicio', [
            'servicio' => [
                'id' => $servicio->id,
                'folio' => 'SVC-' . str_pad((string) $servicio->id, 5, '0', STR_PAD_LEFT),
                'cliente' => $servicio->cotizacion?->cliente?->nombre ?? '—',
                'tipo' => $servicio->cotizacion?->tipoServicio?->nombre ?? 'Asistencia vial',
                'fecha' => $servicio->created_at?->format('d/m/Y'),
            ],
            'submitUrl' => \Illuminate\Support\Facades\URL::signedRoute('evaluar.publico.store', ['id' => $servicio->id]),
            'yaEvaluado' => (bool) $servicio->calificacionesServicio,
            'esPublico' => true,
        ]);
    }

    public function guardarEvaluacionPublica(Request $request, int $id)
    {
        $validated = $request->validate([
            'estrellas' => ['required', 'integer', 'min:1', 'max:5'],
            'comentario' => ['nullable', 'string', 'max:500'],
        ]);

        $servicio = Servicio::with(['cotizacion', 'calificacionesServicio'])
            ->where('estado', 'finalizado')
            ->findOrFail($id);

        if (!$servicio->calificacionesServicio) {
            \App\Models\CalificacionesServicio::create([
                'servicio_id' => $servicio->id,
                'cliente_id' => $servicio->cotizacion?->cliente_id,
                'calificacion' => (int) $validated['estrellas'],
                'comentarios' => $validated['comentario'] ?? null,
                'fecha_calificacion' => now(),
            ]);
        }

        return redirect(\Illuminate\Support\Facades\URL::signedRoute('evaluar.publico', ['id' => $servicio->id]))
            ->with('success', '¡Gracias por evaluar nuestro servicio!');
    }

    public function reverseGeocode(Request $request, \App\Services\GoogleMapsService $maps)
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        try {
            $direccion = $maps->reverseGeocode((float) $validated['lat'], (float) $validated['lng']);

            return response()->json($direccion);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage() ?: 'No se pudo obtener la dirección para esas coordenadas.',
            ], 422);
        }
    }
}
