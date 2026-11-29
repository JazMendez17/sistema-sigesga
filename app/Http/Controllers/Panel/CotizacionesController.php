<?php

// Controlador de cotizaciones (borrado físico, cálculo seguro en backend y aislamiento multi-tenant)

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Http\Requests\Panel\BuscarRutasCotizacionRequest;
use App\Http\Requests\Panel\CrearPreferenciaPagoRequest;
use App\Http\Requests\Panel\StoreCotizacionRequest;
use App\Mail\CotizacionMail;
use App\Models\BitacoraTiemposServicio;
use App\Models\CatalogoServicio;
use App\Models\Cliente;
use App\Models\Convenio;
use App\Models\ConvenioConceptoAdicional;
use App\Models\ConvenioTarifa;
use App\Models\Cotizacione;
use App\Models\Notificacione;
use App\Models\Operadore;
use App\Models\PagoCotizacionIntento;
use App\Models\Servicio;
use App\Models\TarifasEmpresa;
use App\Models\Unidade;
use App\Models\Usuario;
use App\Services\GoogleMapsService;
use App\Services\MercadoPagoService;
use App\Services\PagoCotizacionService;
use App\Services\WhatsAppService;
use App\Support\Auditoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;

class CotizacionesController extends Controller
{
    private const ROLES_GESTION = ['superadmin', 'admin', 'cotizador'];

    /** Recalcula los importes financieros en el servidor y garantiza valores no nulos. */
    private function recalcularMontos(array $data): array
    {
        $distancia = max(0.0, (float) ($data['distancia_km'] ?? 0));
        $banderazo = max(0.0, (float) ($data['costo_banderazo'] ?? 0));
        $costoKm = max(0.0, (float) ($data['costo_km'] ?? 0));
        $kmIncluidos = max(0.0, (float) ($data['km_incluidos'] ?? 0));
        $kmExcedente = round(max(0.0, $distancia - $kmIncluidos), 2);
        $cargoZona = max(0.0, (float) ($data['cargo_zona_especial'] ?? 0));
        $incluyePeajes = (bool) ($data['incluye_peajes'] ?? false);
        $casetas = max(0.0, (float) ($data['costo_aprox_casetas'] ?? 0));
        $descuentoPct = max(0.0, min(100.0, (float) ($data['descuento_pct'] ?? 0)));

        $bruto = round($banderazo + ($kmExcedente * $costoKm) + $cargoZona, 2);
        $subtotalNeto = round(max($banderazo, $bruto * (1 - $descuentoPct / 100)), 2);
        $montoDescuento = round(max(0.0, $bruto - $subtotalNeto), 2);
        $montoIva = round($subtotalNeto * 0.16, 2);
        $casetasCobrar = $incluyePeajes ? 0.0 : $casetas;
        $costoTotal = round($subtotalNeto + $montoIva + $casetasCobrar, 2);

        $data['km_incluidos'] = $kmIncluidos;
        $data['km_excedente'] = $kmExcedente;
        $data['cargo_zona_especial'] = $cargoZona;
        $data['incluye_peajes'] = $incluyePeajes;
        $data['costo_aprox_casetas'] = $casetas;
        $data['descuento_pct'] = $descuentoPct;
        $data['subtotal'] = $subtotalNeto;
        $data['monto_descuento'] = $montoDescuento;
        $data['monto_iva'] = $montoIva;
        $data['costo_total'] = $costoTotal;

        return $data;
    }

    public function index()
    {
        $empresaId = Auth::user()->empresa_id;

        $cotizaciones = Cotizacione::with(['cliente', 'tipoServicio', 'usuarioCreador'])
            ->where('empresa_id', $empresaId)
            ->latest()
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'folio' => $c->folio ?? 'COT-' . str_pad((string) $c->id, 5, '0', STR_PAD_LEFT),
                'cliente' => $c->cliente?->nombre ?? '—',
                'tipo' => $c->tipoServicio?->nombre ?? '—',
                'origen' => $c->origen_direccion ?? '—',
                'destino' => $c->destino_direccion ?? '—',
                'total' => (float) ($c->costo_total ?? 0),
                'estatus' => $c->estatus ?? 'pendiente',
                'fecha' => $c->created_at?->format('d/m/Y'),
            ]);

        return Inertia::render('Panel/Cotizaciones/Index', [
            'cotizaciones' => $cotizaciones,
        ]);
    }

    public function create()
    {
        $user = Auth::user();
        $empresaId = $user->empresa_id;
        $esCliente = $user->rol === 'cliente';
        $clienteActual = $esCliente ? $this->obtenerOCrearClienteParaUsuario($user) : null;

        return Inertia::render('Panel/Cotizaciones/Create', [
            'esCliente' => $esCliente,
            'clienteActual' => $clienteActual ? [
                'id' => $clienteActual->id,
                'nombre' => $clienteActual->nombre,
                'apellido_paterno' => $clienteActual->apellido_paterno,
                'apellido_materno' => $clienteActual->apellido_materno,
                'aseguradora_id' => $clienteActual->aseguradora_id,
            ] : null,
            'clientes' => $esCliente
                ? collect([$clienteActual])->filter()->map(fn ($c) => [
                    'id' => $c->id,
                    'nombre' => $c->nombre,
                    'apellido_paterno' => $c->apellido_paterno,
                    'apellido_materno' => $c->apellido_materno,
                    'aseguradora_id' => $c->aseguradora_id,
                ])->values()
                : Cliente::where('empresa_id', $empresaId)->get(['id', 'nombre', 'apellido_paterno', 'apellido_materno', 'aseguradora_id']),
            'tiposServicio' => CatalogoServicio::where('empresa_id', $empresaId)->where('activo', true)->get(['id', 'nombre']),
            'googleMapsKey' => config('services.google.frontend_key'),
        ]);
    }

    public function rutas(BuscarRutasCotizacionRequest $request)
    {
        try {
            $resultado = app(GoogleMapsService::class)->rutas($request->validated());

            return response()->json(['ok' => true] + $resultado);
        } catch (RuntimeException $e) {
            Log::warning('Error de Google Routes API al cotizar', ['error' => $e->getMessage()]);

            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error inesperado al calcular rutas', ['error' => $e->getMessage()]);

            return response()->json([
                'ok' => false,
                'error' => 'No se pudieron calcular las rutas en este momento. Intenta de nuevo.',
            ], 422);
        }
    }

    public function store(StoreCotizacionRequest $request)
    {
        $user = Auth::user();
        $esCliente = $user->rol === 'cliente';

        $data = $this->recalcularMontos($request->validated());
        $data['empresa_id'] = $user->empresa_id;
        $data['usuario_creador_id'] = $user->id;
        $data['estatus'] = 'pendiente';

        if ($esCliente) {
            $clienteActual = $this->obtenerOCrearClienteParaUsuario($user);
            $data['cliente_id'] = $clienteActual->id;
        }

        $clienteSeleccionado = Cliente::where('empresa_id', $user->empresa_id)->find($data['cliente_id']);
        $requierePagoTarjeta = empty($data['convenio_aplicado_id']) && empty($clienteSeleccionado?->aseguradora_id);
        $data['requiere_pago_tarjeta'] = $requierePagoTarjeta;
        $data['estatus_pago'] = $requierePagoTarjeta ? 'pendiente' : 'no_requerido';

        $cotizacion = DB::transaction(function () use ($data, $esCliente) {
            if (empty($data['folio'])) {
                $folios = Cotizacione::query()
                    ->where('folio', 'like', 'COT-%')
                    ->lockForUpdate()
                    ->pluck('folio');

                $maxNum = 0;
                foreach ($folios as $folio) {
                    if (preg_match('/^COT-(\d+)$/', (string) $folio, $m)) {
                        $maxNum = max($maxNum, (int) $m[1]);
                    }
                }
                $data['folio'] = 'COT-' . str_pad((string) ($maxNum + 1), 5, '0', STR_PAD_LEFT);
            }

            $cotizacion = Cotizacione::create($data);
            $cliente = Cliente::with('usuario')->find($cotizacion->cliente_id);
            $usuarioCliente = $cliente?->usuario;

            if ($usuarioCliente) {
                WhatsAppService::sinReenvioAutomatico(function () use ($cotizacion, $usuarioCliente, $esCliente): void {
                    $this->crearNotificacion(
                        $cotizacion->empresa_id,
                        $usuarioCliente->id,
                        $esCliente
                            ? "Tu solicitud de cotización {$cotizacion->folio} fue enviada a revisión."
                            : "Nueva cotización {$cotizacion->folio} disponible para revisión y aprobación en tu portal."
                    );
                });
            }

            $this->notificarRolesCotizacion(
                $cotizacion,
                $esCliente
                    ? "El cliente {$cliente?->nombre} envió la cotización {$cotizacion->folio} a revisión."
                    : "Nueva cotización {$cotizacion->folio} creada para {$cliente?->nombre}. Pendiente de aprobación del cliente."
            );

            return $cotizacion;
        });

        $cliente = Cliente::with(['usuario', 'aseguradora'])->find($cotizacion->cliente_id);
        $correo = $cliente?->email ?: $cliente?->usuario?->email;
        $enviado = true;

        if ($correo) {
            try {
                Mail::to($correo)->send(new CotizacionMail($cotizacion->load('cliente.aseguradora', 'tipoServicio')));
            } catch (\Throwable $e) {
                $enviado = false;
                Log::error('Error al enviar cotización por email', [
                    'cotizacion_id' => $cotizacion->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $telefonoCliente = $cliente?->telefono ?: $cliente?->usuario?->telefono;
        if ($telefonoCliente) {
            $totalFmt = number_format((float) $cotizacion->costo_total, 2);
            $textoWhatsApp = $esCliente
                ? "SIGESGA: Recibimos tu solicitud de cotización {$cotizacion->folio} por \${$totalFmt} MXN. Fue enviada a revisión y te notificaremos cualquier actualización."
                : "SIGESGA: Tu cotización {$cotizacion->folio} por \${$totalFmt} MXN está lista para revisión y aprobación en tu portal.";

            app(WhatsAppService::class)->enviarTexto(
                (int) $cotizacion->empresa_id,
                $telefonoCliente,
                $textoWhatsApp,
                true,
                $cliente?->nombre ?: 'Cliente'
            );
        }

        if ($esCliente) {
            return redirect()->route('panel.cotizaciones.show.cliente', $cotizacion->id)
                ->with('success', $enviado
                    ? "Cotización {$cotizacion->folio} enviada a revisión. Te enviamos la confirmación por correo y WhatsApp."
                    : "Cotización {$cotizacion->folio} enviada a revisión (no se pudo enviar el correo).");
        }

        return redirect()->route('panel.cotizaciones.index')
            ->with('success', $enviado
                ? 'Cotización creada correctamente.'
                : 'Cotización creada, pero no se pudo enviar el correo al cliente.');
    }

    /** Obtiene o crea la ficha de Cliente vinculada al usuario autenticado con rol cliente. */
    private function obtenerOCrearClienteParaUsuario(Usuario $user): Cliente
    {
        $cliente = Cliente::where('empresa_id', $user->empresa_id)
            ->where('usuario_id', $user->id)
            ->first();

        if ($cliente) {
            return $cliente;
        }

        if (!empty($user->email)) {
            $porEmail = Cliente::where('empresa_id', $user->empresa_id)
                ->where('email', $user->email)
                ->whereNull('usuario_id')
                ->first();
            if ($porEmail) {
                $porEmail->update(['usuario_id' => $user->id]);
                return $porEmail;
            }
        }

        return Cliente::create([
            'empresa_id' => $user->empresa_id,
            'usuario_id' => $user->id,
            'nombre' => $user->name ?: 'Cliente',
            'email' => $user->email,
            'telefono' => $user->telefono,
            'tipo_cliente' => 'persona_fisica',
            'nacionalidad' => 'Mexicana',
        ]);
    }

    public function show($id)
    {
        $user = Auth::user();
        abort_unless(in_array($user->rol, ['superadmin', 'admin', 'cotizador', 'cliente'], true), 403);

        $query = Cotizacione::with(['cliente.aseguradora', 'convenioAplicado', 'tipoServicio', 'usuarioCreador', 'servicio', 'ultimoPago'])
            ->where('empresa_id', $user->empresa_id);

        if ($user->rol === 'cliente') {
            $cliente = Cliente::where('empresa_id', $user->empresa_id)
                ->where('usuario_id', $user->id)
                ->first();
            if (!$cliente) {
                abort(404);
            }
            $query->where('cliente_id', $cliente->id);
        }

        $cotizacion = $query->findOrFail($id);

        $estadosActivos = ['asignado', 'inicio_servicio', 'en_sitio_origen', 'salida_destino', 'en_destino'];
        $unidadesOcupadas = Servicio::where('empresa_id', $user->empresa_id)
            ->whereIn('estado', $estadosActivos)
            ->select('unidad_id');
        $operadoresOcupados = Servicio::where('empresa_id', $user->empresa_id)
            ->whereIn('estado', $estadosActivos)
            ->select('operador_id');

        $requierePagoTarjeta = $cotizacion->necesitaPagoTarjeta();
        $estatusPago = $cotizacion->estatus_pago ?: ($requierePagoTarjeta ? 'pendiente' : 'no_requerido');
        $ultimoPago = $cotizacion->ultimoPago;
        $mpConfig = MercadoPagoService::obtenerConfigMercadoPago((int) $cotizacion->empresa_id);
        $intentoPendiente = $estatusPago !== 'pagado'
            ? PagoCotizacionIntento::where('cotizacion_id', $cotizacion->id)
                ->where('estado', 'pendiente')
                ->whereNotNull('mercadopago_payment_id')
                ->where('mercadopago_payment_id', '!=', '')
                ->latest('id')
                ->first()
            : null;

        return Inertia::render('Panel/Cotizaciones/Show', [
            'mercadoPagoActivo' => $mpConfig['activo'],
            'cotizacion' => [
                'id' => $cotizacion->id,
                'folio' => $cotizacion->folio ?? 'COT-' . str_pad((string) $cotizacion->id, 5, '0', STR_PAD_LEFT),
                'cliente' => $cotizacion->cliente?->nombre ?? '—',
                'aseguradora' => $cotizacion->cliente?->aseguradora?->nombre,
                'convenio' => $cotizacion->convenioAplicado?->nombre_convenio_poliza,
                'tiene_convenio' => !$requierePagoTarjeta,
                'requiere_pago_tarjeta' => $requierePagoTarjeta,
                'estatus_pago' => $estatusPago,
                'pago_pendiente' => $intentoPendiente ? [
                    'referencia' => $intentoPendiente->referencia,
                    'payment_id' => $intentoPendiente->mercadopago_payment_id,
                ] : null,
                'pagada_at' => $cotizacion->pagada_at?->format('d/m/Y H:i'),
                'pago' => $ultimoPago ? [
                    'id' => $ultimoPago->id,
                    'referencia' => $ultimoPago->referencia,
                    'clave_rastreo' => $ultimoPago->pasarela_transaccion_id,
                    'pasarela' => $ultimoPago->pasarela,
                    'monto' => (float) $ultimoPago->monto,
                    'moneda' => $ultimoPago->moneda,
                    'tarjeta_marca' => $ultimoPago->tarjeta_marca,
                    'tarjeta_ultimos4' => $ultimoPago->tarjeta_ultimos4,
                    'tarjeta_titular' => $ultimoPago->tarjeta_titular,
                    'tiene_tarjeta' => $ultimoPago->tieneTarjeta(),
                    'metodo_descripcion' => $ultimoPago->descripcionMetodo(),
                    'pagado_en' => $ultimoPago->pagado_en?->format('d/m/Y H:i'),
                    'estatus' => $ultimoPago->estatus,
                ] : null,
                'fecha' => $cotizacion->created_at?->format('d/m/Y'),
                'tipo' => $cotizacion->tipoServicio?->nombre ?? '—',
                'estatus' => $cotizacion->estatus ?? 'pendiente',
                'origen' => $cotizacion->origen_direccion ?? '—',
                'destino' => $cotizacion->destino_direccion ?? '—',
                'distancia' => (float) ($cotizacion->distancia_km ?? 0),
                'banderazo' => (float) ($cotizacion->costo_banderazo ?? 0),
                'km_incluidos' => (float) ($cotizacion->km_incluidos ?? 0),
                'km_excedente' => (float) ($cotizacion->km_excedente ?? 0),
                'costo_km' => (float) ($cotizacion->costo_km ?? 0),
                'cargo_zona_especial' => (float) ($cotizacion->cargo_zona_especial ?? 0),
                'subtotal' => (float) ($cotizacion->subtotal ?? 0),
                'descuento_pct' => (float) ($cotizacion->descuento_pct ?? 0),
                'monto_descuento' => (float) ($cotizacion->monto_descuento ?? 0),
                'iva' => (float) ($cotizacion->monto_iva ?? 0),
                'casetas' => (float) ($cotizacion->costo_aprox_casetas ?? 0),
                'incluye_peajes' => (bool) ($cotizacion->incluye_peajes ?? false),
                'total_estimado' => (float) ($cotizacion->costo_total ?? 0),
                'usuario_creador' => $cotizacion->usuarioCreador?->name ?? '—',
                'servicio_id' => $cotizacion->servicio?->id,
                'cliente_aprobada_at' => $cotizacion->cliente_aprobada_at,
                'aprobada_internamente_at' => $cotizacion->aprobada_internamente_at,
                'puede_aprobar_cliente' => $user->rol === 'cliente'
                    && !$cotizacion->cliente_aprobada_at
                    && $cotizacion->estatus === 'pendiente',
                'puede_pagar' => $estatusPago !== 'pagado'
                    && $cotizacion->estatus !== 'rechazado'
                    && round((float) $cotizacion->costo_total, 2) > 0,
                'es_cliente' => $user->rol === 'cliente',
            ],
            'operadores' => $user->rol === 'cliente' ? [] : Operadore::with('empleado')
                ->where('empresa_id', $user->empresa_id)
                ->where('disponible', true)
                ->whereNotIn('id', $operadoresOcupados)
                ->get()
                ->map(fn ($o) => [
                    'id' => $o->id,
                    'nombre' => $o->empleado?->nombre ? trim($o->empleado->nombre . ' ' . ($o->empleado->apellido_paterno ?? '')) : ('Operador #' . $o->id),
                ]),
            'unidades' => $user->rol === 'cliente' ? [] : Unidade::where('empresa_id', $user->empresa_id)
                ->where('activo', true)
                ->whereNotIn('id', $unidadesOcupadas)
                ->get(['id', 'placas', 'numero_economico']),
        ]);
    }

    public function aprobar(Request $request, $id)
    {
        $empresaId = auth()->user()->empresa_id;
        $cotizacion = Cotizacione::where('empresa_id', $empresaId)->findOrFail($id);

        if ($cotizacion->estatus !== 'pendiente' || $cotizacion->servicio) {
            return back()->with('error', 'Solo se pueden aprobar cotizaciones en estado pendiente sin servicio asociado.');
        }

        if (!$cotizacion->cliente_aprobada_at) {
            return back()->with('error', 'La cotización debe ser aprobada por el cliente o aseguradora antes de crear el servicio.');
        }

        if ($cotizacion->necesitaPagoTarjeta() && $cotizacion->estatus_pago !== 'pagado') {
            return back()->with('error', 'Esta cotización no cuenta con convenio de aseguradora y requiere pago con tarjeta confirmado antes de crear el servicio.');
        }

        $data = $request->validate([
            'operador_id' => ['required', Rule::exists('operadores', 'id')->where('empresa_id', $empresaId)],
            'unidad_id' => ['required', Rule::exists('unidades', 'id')->where('empresa_id', $empresaId)],
        ]);

        DB::transaction(function () use ($cotizacion, $data, $empresaId) {
            $cotizacion = Cotizacione::where('empresa_id', $empresaId)->lockForUpdate()->findOrFail($cotizacion->id);
            if ($cotizacion->estatus !== 'pendiente' || $cotizacion->servicio()->exists()) {
                throw ValidationException::withMessages(['cotizacion' => 'La cotización ya fue procesada.']);
            }

            $operador = Operadore::where('empresa_id', $empresaId)->lockForUpdate()->findOrFail($data['operador_id']);
            $unidad = Unidade::where('empresa_id', $empresaId)->lockForUpdate()->findOrFail($data['unidad_id']);

            $estadosActivos = ['asignado', 'inicio_servicio', 'en_sitio_origen', 'salida_destino', 'en_destino'];
            $operadorOcupado = Servicio::where('empresa_id', $empresaId)->where('operador_id', $operador->id)->whereIn('estado', $estadosActivos)->exists();
            $unidadOcupada = Servicio::where('empresa_id', $empresaId)->where('unidad_id', $unidad->id)->whereIn('estado', $estadosActivos)->exists();

            if (!$operador->disponible || $operadorOcupado || !$unidad->activo || $unidadOcupada) {
                throw ValidationException::withMessages(['operador_id' => 'El operador o la unidad no están disponibles. Actualiza la página e intenta de nuevo.']);
            }

            $cotizacion->update([
                'estatus' => 'aprobado',
                'aprobada_internamente_at' => now(),
            ]);

            $servicio = Servicio::create([
                'empresa_id' => $cotizacion->empresa_id,
                'cotizacion_id' => $cotizacion->id,
                'operador_id' => $operador->id,
                'unidad_id' => $unidad->id,
                'estado' => 'asignado',
                'cargo_zona_especial' => $cotizacion->cargo_zona_especial ?? 0,
                'costo_final_real' => $cotizacion->costo_total,
            ]);

            BitacoraTiemposServicio::create([
                'servicio_id' => $servicio->id,
                'hora_asignado' => now(),
            ]);

            $operador->update(['disponible' => false]);
        });

        return back()->with('success', 'Cotización aprobada y servicio creado correctamente.');
    }

    public function rechazar(Request $request, $id)
    {
        $cotizacion = Cotizacione::with('servicio')
            ->where('empresa_id', auth()->user()->empresa_id)
            ->findOrFail($id);

        if ($cotizacion->estatus !== 'pendiente' || $cotizacion->servicio) {
            return back()->with('error', 'Solo se pueden rechazar cotizaciones pendientes sin servicio asignado.');
        }

        $cotizacion->update(['estatus' => 'rechazado']);

        return back()->with('success', 'Cotización rechazada.');
    }

    public function aprobarCliente($id)
    {
        $usuario = auth()->user();
        abort_unless($usuario->rol === 'cliente', 403);

        $cliente = Cliente::where('empresa_id', $usuario->empresa_id)
            ->where('usuario_id', $usuario->id)
            ->firstOrFail();

        $estadoResultado = DB::transaction(function () use ($cliente, $id, $usuario) {
            $cotizacion = Cotizacione::with('cliente')
                ->where('empresa_id', $usuario->empresa_id)
                ->where('cliente_id', $cliente->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($cotizacion->estatus !== 'pendiente' || $cotizacion->cliente_aprobada_at) {
                return 'no_disponible';
            }

            if ($cotizacion->necesitaPagoTarjeta() && $cotizacion->estatus_pago !== 'pagado') {
                return 'requiere_pago';
            }

            $cotizacion->update(['cliente_aprobada_at' => now()]);

            $ids = Usuario::where('empresa_id', $cotizacion->empresa_id)
                ->whereIn('rol', self::ROLES_GESTION)
                ->pluck('id')
                ->when($cotizacion->usuario_creador_id, fn ($col) => $col->push($cotizacion->usuario_creador_id))
                ->unique();

            foreach ($ids as $usuarioId) {
                $this->crearNotificacion($cotizacion->empresa_id, $usuarioId,
                    "El cliente aprobó la cotización {$cotizacion->folio}. Requiere aprobación interna.");
            }

            return 'ok';
        });

        if ($estadoResultado === 'requiere_pago') {
            return back()->with('error', 'Esta cotización no cuenta con convenio de aseguradora. Completa el pago en línea con Mercado Pago para aprobarla.');
        }

        if ($estadoResultado !== 'ok') {
            return back()->with('error', 'Esta cotización ya no está disponible para aprobación.');
        }

        return back()->with('success', 'Cotización aprobada. El equipo interno continuará con la autorización.');
    }

    public function pagar(CrearPreferenciaPagoRequest $request, $id, MercadoPagoService $mercadoPago)
    {
        $usuario = auth()->user();
        abort_unless(in_array($usuario->rol, ['superadmin', 'admin', 'cotizador', 'cliente'], true), 403);

        $query = Cotizacione::with('cliente.usuario')
            ->where('empresa_id', $usuario->empresa_id);

        if ($usuario->rol === 'cliente') {
            $cliente = Cliente::where('empresa_id', $usuario->empresa_id)
                ->where('usuario_id', $usuario->id)
                ->firstOrFail();
            $query->where('cliente_id', $cliente->id);
        }

        $cotizacion = $query->findOrFail($id);
        $intento = $mercadoPago->crearPreferencia(
            $cotizacion,
            (string) $request->validated('mp_idempotency_key'),
            $usuario->id
        );

        if ($intento->estado === 'aprobado' || !$intento->checkout_url) {
            return redirect()
                ->route($usuario->rol === 'cliente' ? 'panel.cotizaciones.show.cliente' : 'panel.cotizaciones.show', $cotizacion->id)
                ->with('success', 'Esta cotización ya cuenta con un pago confirmado.');
        }

        return Inertia::location($intento->checkout_url);
    }

    public function retornoPago(
        Request $request,
        string $referencia,
        MercadoPagoService $mercadoPago,
        PagoCotizacionService $pagos
    ) {
        $usuario = auth()->user();
        abort_unless(in_array($usuario->rol, ['superadmin', 'admin', 'cotizador', 'cliente'], true), 403);

        $query = PagoCotizacionIntento::with('cotizacion')
            ->where('empresa_id', $usuario->empresa_id)
            ->where('referencia', $referencia);

        if ($usuario->rol === 'cliente') {
            $cliente = Cliente::where('empresa_id', $usuario->empresa_id)
                ->where('usuario_id', $usuario->id)
                ->firstOrFail();
            $query->whereHas('cotizacion', fn ($cotizacion) => $cotizacion->where('cliente_id', $cliente->id));
        }

        $intento = $query->firstOrFail();
        $rutaCotizacion = $usuario->rol === 'cliente'
            ? route('panel.cotizaciones.show.cliente', $intento->cotizacion_id)
            : route('panel.cotizaciones.show', $intento->cotizacion_id);

        if ($intento->estado === 'aprobado' && $intento->pago_cotizacion_id) {
            return redirect($rutaCotizacion)->with(
                'success',
                "Pago confirmado (Ref: {$intento->referencia}). Ya puedes continuar con la cotización."
            );
        }

        $rawPaymentId = $request->query('payment_id') ?: $request->query('collection_id');
        $paymentId = is_scalar($rawPaymentId) ? trim((string) $rawPaymentId) : '';

        try {
            $pagoMp = null;
            if ($paymentId !== '' && ctype_digit($paymentId)) {
                try {
                    $pagoDirecto = $mercadoPago->consultarPago($intento, $paymentId);
                    if (($pagoDirecto['external_reference'] ?? null) === $intento->referencia) {
                        $pagoMp = $pagoDirecto;
                    }
                } catch (\Throwable $exception) {
                    Log::warning('Mercado Pago direct payment lookup fallback to search', [
                        'referencia' => $referencia,
                        'cotizacion_id' => $intento->cotizacion_id,
                        'empresa_id' => $intento->empresa_id,
                        'payment_id' => $paymentId,
                        'error' => $exception->getMessage(),
                    ]);
                    $pagoMp = null;
                }
            }

            if ($pagoMp === null) {
                $pagoMp = $mercadoPago->buscarPagoPorReferencia($intento);
            }

            Log::info('Mercado Pago return processed', [
                'referencia' => $referencia,
                'cotizacion_id' => $intento->cotizacion_id,
                'empresa_id' => $intento->empresa_id,
                'payment_id' => $pagoMp['id'] ?? ($paymentId !== '' ? $paymentId : null),
                'status' => $pagoMp['status'] ?? null,
            ]);

            if ($pagoMp === null) {
                return redirect($rutaCotizacion)->with(
                    'info',
                    'Mercado Pago todavía está procesando o registrando tu pago. Espera la confirmación automática antes de intentar nuevamente.'
                );
            }

            if (!$mercadoPago->pagoCorrespondeAlIntento($intento, $pagoMp)) {
                $pagos->marcarInconsistencia(
                    $intento,
                    'La referencia, el monto, la moneda o el entorno del pago no coinciden.'
                );

                return redirect($rutaCotizacion)->with(
                    'error',
                    'No se pudo verificar el pago porque los datos no coinciden con la cotización. Contacta al administrador.'
                );
            }

            if (($pagoMp['status'] ?? null) === 'approved') {
                $pago = $pagos->confirmar($intento, $pagoMp);
                if ($pago === null) {
                    return redirect($rutaCotizacion)->with(
                        'error',
                        'Mercado Pago reportó un segundo pago para esta cotización. No se duplicó el registro; contacta al administrador para revisarlo.'
                    );
                }

                return redirect($rutaCotizacion)->with(
                    'success',
                    "Pago confirmado (Ref: {$pago->referencia}). Ya puedes continuar con la cotización."
                );
            }

            $estado = $pagos->registrarNoAprobado($intento, $pagoMp);

            if ($estado === 'pendiente') {
                return redirect($rutaCotizacion)->with(
                    'info',
                    'El pago sigue pendiente de confirmación. Te notificaremos automáticamente en cuanto Mercado Pago lo acredite.'
                );
            }

            return redirect($rutaCotizacion)->with(
                'error',
                'Mercado Pago no aprobó el pago. Puedes intentar con otro método.'
            );
        } catch (\Throwable $exception) {
            Log::error('No se pudo reconciliar el retorno de Mercado Pago', [
                'referencia' => $referencia,
                'cotizacion_id' => $intento->cotizacion_id,
                'empresa_id' => $intento->empresa_id,
                'intento_id' => $intento->id,
                'payment_id' => $paymentId !== '' ? $paymentId : null,
                'error' => $exception->getMessage(),
            ]);

            return redirect($rutaCotizacion)->with(
                'error',
                'No fue posible consultar el estado oficial del pago. Intenta de nuevo en unos momentos.'
            );
        }
    }

    private function tienePagoEnCurso(Cotizacione $cotizacion): bool
    {
        return PagoCotizacionIntento::where('cotizacion_id', $cotizacion->id)
            ->whereIn('estado', ['creando', 'pendiente', 'rechazado'])
            ->get(['estado', 'request_payload', 'updated_at'])
            ->contains(function (PagoCotizacionIntento $intento): bool {
                if ($intento->estado === 'pendiente') {
                    return true;
                }

                if ($intento->estado === 'creando') {
                    return $intento->updated_at?->greaterThan(now()->subMinutes(10)) ?? false;
                }

                $snapshot = is_array($intento->request_payload) ? $intento->request_payload : [];

                return isset($snapshot['expira_en'])
                    && \Carbon\Carbon::parse($snapshot['expira_en'])->greaterThan(now());
            });
    }

    protected function crearNotificacion(int $empresaId, int $usuarioId, string $mensaje): void
    {
        Notificacione::create([
            'empresa_id' => $empresaId,
            'usuario_id' => $usuarioId,
            'mensaje' => $mensaje,
            'canal' => 'sistema_push',
            'estado' => 'pendiente',
        ]);
    }

    protected function notificarRolesCotizacion(Cotizacione $cotizacion, string $mensaje): void
    {
        Usuario::where('empresa_id', $cotizacion->empresa_id)
            ->whereIn('rol', self::ROLES_GESTION)
            ->where('id', '!=', auth()->id())
            ->pluck('id')
            ->each(fn ($usuarioId) => $this->crearNotificacion($cotizacion->empresa_id, $usuarioId, $mensaje));
    }

    public function edit($id)
    {
        $empresaId = Auth::user()->empresa_id;
        $cotizacion = Cotizacione::with('servicio')
            ->where('empresa_id', $empresaId)
            ->findOrFail($id);

        if ($cotizacion->estatus === 'aprobado'
            || $cotizacion->servicio
            || $cotizacion->estatus_pago === 'pagado'
            || $this->tienePagoEnCurso($cotizacion)) {
            return redirect()->route('panel.cotizaciones.show', $cotizacion->id)
                ->with('error', 'No se puede editar una cotización aprobada, pagada, con servicio asociado o con un pago en curso.');
        }

        return Inertia::render('Panel/Cotizaciones/Create', [
            'cotizacion' => $cotizacion,
            'clientes' => Cliente::where('empresa_id', $empresaId)->get(['id', 'nombre', 'apellido_paterno', 'apellido_materno', 'aseguradora_id']),
            'tiposServicio' => CatalogoServicio::where('empresa_id', $empresaId)->get(['id', 'nombre']),
            'googleMapsKey' => config('services.google.frontend_key'),
        ]);
    }

    public function update(StoreCotizacionRequest $request, $id)
    {
        $cotizacion = Cotizacione::with('servicio')
            ->where('empresa_id', auth()->user()->empresa_id)
            ->findOrFail($id);

        if ($cotizacion->estatus === 'aprobado'
            || $cotizacion->servicio
            || $cotizacion->estatus_pago === 'pagado'
            || $this->tienePagoEnCurso($cotizacion)) {
            return redirect()->route('panel.cotizaciones.index')
                ->with('error', 'No se puede modificar una cotización aprobada, pagada, con servicio asignado o con un pago en curso.');
        }

        $data = $this->recalcularMontos($request->validated());
        if (empty($data['folio'])) {
            unset($data['folio']);
        }

        $clienteSeleccionado = Cliente::where('empresa_id', auth()->user()->empresa_id)->find($data['cliente_id']);
        $requierePagoTarjeta = empty($data['convenio_aplicado_id']) && empty($clienteSeleccionado?->aseguradora_id);
        $data['requiere_pago_tarjeta'] = $requierePagoTarjeta;
        $data['estatus_pago'] = $requierePagoTarjeta ? 'pendiente' : 'no_requerido';

        $cotizacion->update($data);

        // Notificar al cliente sobre la actualización de su cotización (sistema + correo + WhatsApp)
        $clienteActualizado = Cliente::with(['usuario', 'aseguradora'])->find($cotizacion->cliente_id);
        $totalFmt = number_format((float) $cotizacion->costo_total, 2);

        if ($clienteActualizado?->usuario_id) {
            $this->crearNotificacion(
                $cotizacion->empresa_id,
                $clienteActualizado->usuario_id,
                "Tu cotización {$cotizacion->folio} fue modificada. Nuevo total estimado: \${$totalFmt} MXN. Revísala en tu portal."
            );
        }

        $correo = $clienteActualizado?->email ?: $clienteActualizado?->usuario?->email;
        if ($correo) {
            try {
                Mail::to($correo)->send(new CotizacionMail($cotizacion->load('cliente.aseguradora', 'tipoServicio')));
            } catch (\Throwable $e) {
                Log::error('Error al enviar correo de cotización actualizada', [
                    'cotizacion_id' => $cotizacion->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $telefono = $clienteActualizado?->telefono ?: $clienteActualizado?->usuario?->telefono;
        if ($telefono) {
            app(WhatsAppService::class)->enviarTexto(
                (int) $cotizacion->empresa_id,
                $telefono,
                "SIGESGA: Tu cotización {$cotizacion->folio} fue actualizada. Nuevo total: \${$totalFmt} MXN. Revísala en tu portal."
            );
        }

        return redirect()->route('panel.cotizaciones.index')
            ->with('success', 'Cotización actualizada correctamente y notificada al cliente.');
    }

    // Borrado físico real de la cotización
    public function destroy($id)
    {
        $cotizacion = Cotizacione::with('servicio')
            ->where('empresa_id', auth()->user()->empresa_id)
            ->findOrFail($id);

        if ($cotizacion->servicio || $this->tienePagoEnCurso($cotizacion)) {
            return back()->with('error', 'No se puede eliminar una cotización con servicio asociado o con un pago en curso.');
        }

        DB::transaction(function () use ($cotizacion) {
            Auditoria::registrar($cotizacion);
            $cotizacion->delete();
        });

        return redirect()->route('panel.cotizaciones.index')
            ->with('success', 'Cotización eliminada físicamente de forma correcta.');
    }

    public function misCotizaciones()
    {
        $user = auth()->user();
        $cliente = Cliente::where('empresa_id', $user->empresa_id)
            ->where('usuario_id', $user->id)
            ->first();

        if (!$cliente) {
            return Inertia::render('Panel/ClienteCotizaciones', ['cotizaciones' => []]);
        }

        $mpConfig = MercadoPagoService::obtenerConfigMercadoPago((int) $user->empresa_id);
        $cotizaciones = Cotizacione::where('empresa_id', $user->empresa_id)
            ->where('cliente_id', $cliente->id)
            ->with(['tipoServicio', 'cliente'])
            ->latest()
            ->get()
            ->map(function ($c) use ($mpConfig) {
                $requierePago = $c->necesitaPagoTarjeta();
                $estatusPago = $c->estatus_pago ?: ($requierePago ? 'pendiente' : 'no_requerido');

                return [
                    'id' => $c->id,
                    'folio' => $c->folio ?? 'COT-' . str_pad((string) $c->id, 5, '0', STR_PAD_LEFT),
                    'tipo' => $c->tipoServicio?->nombre ?? '—',
                    'origen' => $c->origen_direccion ?? '—',
                    'destino' => $c->destino_direccion ?? '—',
                    'estatus' => $c->estatus,
                    'estatus_pago' => $estatusPago,
                    'requiere_pago_tarjeta' => $requierePago,
                    'puede_pagar' => $mpConfig['activo']
                        && $estatusPago !== 'pagado'
                        && $c->estatus !== 'rechazado'
                        && round((float) $c->costo_total, 2) > 0,
                    'fecha' => $c->created_at?->format('d/m/Y'),
                    'total' => '$' . number_format($c->costo_total ?? 0, 2),
                ];
            });

        return Inertia::render('Panel/ClienteCotizaciones', ['cotizaciones' => $cotizaciones]);
    }

    public function obtenerTarifa(Request $request)
    {
        $user = auth()->user();
        $empresaId = $user->empresa_id;
        $cliente = $user->rol === 'cliente'
            ? $this->obtenerOCrearClienteParaUsuario($user)->load('aseguradora')
            : Cliente::with('aseguradora')->where('empresa_id', $empresaId)->find($request->cliente_id);
        $tipoServicioId = $request->tipo_servicio_id;

        if (!$cliente || !$tipoServicioId || !CatalogoServicio::where('empresa_id', $empresaId)->whereKey($tipoServicioId)->exists()) {
            return response()->json(null);
        }

        if ($cliente->aseguradora_id) {
            $hoy = now()->toDateString();
            $convenio = Convenio::where('aseguradora_id', $cliente->aseguradora_id)
                ->where('empresa_id', $empresaId)
                ->where('estatus', 'vigente')
                ->where(fn ($q) => $q->whereNull('fecha_inicio')->orWhere('fecha_inicio', '<=', $hoy))
                ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $hoy))
                ->first();

            if ($convenio) {
                $tarifa = ConvenioTarifa::where('convenio_id', $convenio->id)
                    ->where('servicio_id', $tipoServicioId)
                    ->first();

                $conceptos = ConvenioConceptoAdicional::where('convenio_id', $convenio->id)->first();
                $cubreCasetas = (bool) ($conceptos?->cubre_casetas ?? $convenio->cubre_casetas_peaje ?? false);

                if ($tarifa || $convenio->costo_banderazo !== null || $convenio->costo_km !== null) {
                    return response()->json([
                        'origen' => 'convenio',
                        'convenio_id' => $convenio->id,
                        'convenio_nombre' => $convenio->nombre_convenio_poliza,
                        'banderazo' => (float) ($tarifa?->banderazo ?? $convenio->costo_banderazo ?? 0),
                        'km_incluidos' => (float) ($tarifa?->km_incluidos ?? $convenio->km_seguros_incluidos ?? 0),
                        'costo_km_extra' => (float) ($tarifa?->costo_km_extra ?? $convenio->costo_km ?? 0),
                        'cubre_casetas' => $cubreCasetas,
                        'incluye_casetas' => $cubreCasetas,
                        'tarifa_nocturna_recargo_pct' => (float) ($tarifa?->tarifa_nocturna_recargo_pct ?? 0),
                        'tarifa_domingo_festivo_recargo_pct' => (float) ($tarifa?->tarifa_domingo_festivo_recargo_pct ?? 0),
                        'minutos_espera_incluidos' => (int) ($tarifa?->minutos_espera_incluidos ?? 0),
                        'costo_espera_adicional_hora' => (float) ($tarifa?->costo_espera_adicional_hora ?? 0),
                        'descuento_pct' => (float) ($tarifa?->descuento_pct ?? 0),
                    ]);
                }
            }
        }

        $tarifaPropia = TarifasEmpresa::where('tipo_servicio_id', $tipoServicioId)
            ->where('empresa_id', $empresaId)
            ->where('activo', true)
            ->first();

        if ($tarifaPropia) {
            return response()->json([
                'origen' => 'propia',
                'tarifa_empresa_id' => $tarifaPropia->id,
                'banderazo' => (float) ($tarifaPropia->costo_banderazo ?? 0),
                'km_incluidos' => (float) ($tarifaPropia->km_incluidos ?? 0),
                'costo_km_extra' => (float) ($tarifaPropia->costo_km_extra ?? $tarifaPropia->costo_km ?? 0),
                'cubre_casetas' => (bool) $tarifaPropia->cubre_casetas_peaje,
                'incluye_casetas' => (bool) $tarifaPropia->cubre_casetas_peaje,
                'descuento_pct' => (float) ($tarifaPropia->descuento_pct ?? 0),
            ]);
        }

        return response()->json(null);
    }
}
