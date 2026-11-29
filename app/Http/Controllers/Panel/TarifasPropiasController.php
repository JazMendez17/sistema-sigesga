<?php

// Controlador de tarifas propias (borrado físico y defaults NOT NULL)

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Http\Requests\Panel\StoreTarifaPropiaRequest;
use App\Mail\CotizacionMail;
use App\Models\CatalogoServicio;
use App\Models\Cotizacione;
use App\Models\Notificacione;
use App\Models\PagoCotizacionIntento;
use App\Models\TarifasEmpresa;
use App\Services\WhatsAppService;
use App\Support\Auditoria;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;

class TarifasPropiasController extends Controller
{
    public function index()
    {
        $empresaId = Auth::user()->empresa_id;

        $tarifas = TarifasEmpresa::with('tipoServicio')
            ->where('empresa_id', $empresaId)
            ->latest()
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'nombre' => $t->nombre_tarifa ?? '—',
                'tipo_servicio' => $t->tipoServicio?->nombre ?? $t->servicio ?? '—',
                'ruta' => $t->tipo_ruta ?? '—',
                'banderazo' => (float) ($t->costo_banderazo ?? 0),
                'costo_km' => (float) ($t->costo_km_extra ?? $t->costo_km ?? 0),
                'activo' => (bool) ($t->activo ?? true),
            ]);

        return Inertia::render('Panel/TarifasPropias/Index', [
            'tarifas' => $tarifas,
        ]);
    }

    public function create()
    {
        $empresaId = Auth::user()->empresa_id;

        return Inertia::render('Panel/TarifasPropias/Create', [
            'tiposServicio' => CatalogoServicio::where('empresa_id', $empresaId)->get(['id', 'nombre']),
        ]);
    }

    public function store(StoreTarifaPropiaRequest $request)
    {
        $data = $request->validated();
        $data['empresa_id'] = Auth::user()->empresa_id;
        $data['km_incluidos'] = $data['km_incluidos'] ?? 0;
        $data['activo'] = $request->has('activo') ? $request->boolean('activo') : true;
        $data['cubre_casetas_peaje'] = $request->boolean('cubre_casetas_peaje');

        TarifasEmpresa::create($data);

        return redirect()->route('panel.tarifas-propias.index')
            ->with('success', 'Tarifa creada correctamente');
    }

    public function edit($id)
    {
        $empresaId = Auth::user()->empresa_id;

        return Inertia::render('Panel/TarifasPropias/Create', [
            'tarifa' => TarifasEmpresa::where('empresa_id', $empresaId)->findOrFail($id),
            'tiposServicio' => CatalogoServicio::where('empresa_id', $empresaId)->get(['id', 'nombre']),
        ]);
    }

    public function update(StoreTarifaPropiaRequest $request, $id)
    {
        $tarifa = TarifasEmpresa::where('empresa_id', auth()->user()->empresa_id)->findOrFail($id);

        $data = $request->validated();
        $data['km_incluidos'] = $data['km_incluidos'] ?? 0;
        $data['activo'] = $request->boolean('activo');
        $data['cubre_casetas_peaje'] = $request->boolean('cubre_casetas_peaje');
        $tarifa->update($data);

        $actualizadas = $this->recalcularCotizacionesPendientes($tarifa);
        $mensaje = $actualizadas > 0
            ? "Tarifa actualizada correctamente. Se recalcularon y notificaron {$actualizadas} cotización(es) pendiente(s) sin convenio."
            : 'Tarifa actualizada correctamente';

        return redirect()->route('panel.tarifas-propias.index')
            ->with('success', $mensaje);
    }

    /** Recalcula y notifica cotizaciones pendientes sin convenio ni pago cuando cambia una tarifa propia. */
    private function recalcularCotizacionesPendientes(TarifasEmpresa $tarifa): int
    {
        $cotizaciones = Cotizacione::with(['cliente.usuario', 'cliente.aseguradora', 'tipoServicio'])
            ->where('empresa_id', $tarifa->empresa_id)
            ->where('estatus', 'pendiente')
            ->whereNull('convenio_aplicado_id')
            ->where(fn ($q) => $q->whereNull('estatus_pago')->orWhere('estatus_pago', '!=', 'pagado'))
            ->whereDoesntHave('servicio')
            ->where(function ($q) use ($tarifa) {
                $q->where('tarifa_empresa_aplicada_id', $tarifa->id);
                if ($tarifa->tipo_servicio_id) {
                    $q->orWhere('tipo_servicio_id', $tarifa->tipo_servicio_id);
                }
            })
            ->get();

        $actualizadas = 0;

        foreach ($cotizaciones as $cotizacion) {
            if ($cotizacion->cliente?->aseguradora_id !== null) {
                continue;
            }

            $banderazo = max(0.0, (float) ($tarifa->costo_banderazo ?? 0));
            $kmIncluidos = max(0.0, (float) ($tarifa->km_incluidos ?? 0));
            $costoKm = max(0.0, (float) ($tarifa->costo_km_extra ?? $tarifa->costo_km ?? 0));
            $distanciaKm = max(0.0, (float) ($cotizacion->distancia_km ?? 0));
            $kmExcedente = max(0.0, $distanciaKm - $kmIncluidos);
            $cargoZona = max(0.0, (float) ($cotizacion->cargo_zona_especial ?? 0));
            $incluyePeajes = (bool) ($tarifa->cubre_casetas_peaje ?? false);
            $casetas = max(0.0, (float) ($cotizacion->costo_aprox_casetas ?? 0));
            $descuentoPct = max(0.0, min(100.0, (float) ($tarifa->descuento_pct ?? 0)));

            $bruto = round($banderazo + ($kmExcedente * $costoKm) + $cargoZona, 2);
            $subtotalNeto = round(max($banderazo, $bruto * (1 - $descuentoPct / 100)), 2);
            $montoDescuento = round(max(0.0, $bruto - $subtotalNeto), 2);
            $montoIva = round($subtotalNeto * 0.16, 2);
            $casetasCobrar = $incluyePeajes ? 0.0 : $casetas;
            $costoTotal = round($subtotalNeto + $montoIva + $casetasCobrar, 2);

            $cotizacion->update([
                'tarifa_empresa_aplicada_id' => $tarifa->id,
                'costo_banderazo' => $banderazo,
                'km_incluidos' => $kmIncluidos,
                'km_excedente' => $kmExcedente,
                'costo_km' => $costoKm,
                'incluye_peajes' => $incluyePeajes,
                'descuento_pct' => $descuentoPct,
                'subtotal' => $subtotalNeto,
                'monto_descuento' => $montoDescuento,
                'monto_iva' => $montoIva,
                'costo_total' => $costoTotal,
            ]);

            // Invalida preferencias previas sin pago para que Mercado Pago genere el nuevo monto
            PagoCotizacionIntento::where('cotizacion_id', $cotizacion->id)
                ->where('estado', 'pendiente')
                ->where(fn ($q) => $q->whereNull('mercadopago_payment_id')->orWhere('mercadopago_payment_id', ''))
                ->update([
                    'estado' => 'error',
                    'mensaje_error' => 'El monto de la cotización se actualizó por ajuste de tarifa.',
                ]);

            $actualizadas++;
            $totalFmt = number_format($costoTotal, 2);
            $cliente = $cotizacion->cliente;

            if ($cliente?->usuario_id) {
                WhatsAppService::sinReenvioAutomatico(function () use ($cotizacion, $cliente, $totalFmt): void {
                    Notificacione::create([
                        'empresa_id' => $cotizacion->empresa_id,
                        'usuario_id' => $cliente->usuario_id,
                        'mensaje' => "Tu cotización {$cotizacion->folio} fue actualizada por ajuste de tarifa. Nuevo total: \${$totalFmt} MXN.",
                        'canal' => 'sistema_push',
                        'estado' => 'pendiente',
                    ]);
                });
            }

            $correo = $cliente?->email ?: $cliente?->usuario?->email;
            if ($correo) {
                try {
                    Mail::to($correo)->send(new CotizacionMail($cotizacion->fresh(['cliente.aseguradora', 'tipoServicio'])));
                } catch (\Throwable $e) {
                    Log::error('Error al enviar correo de cotización recalculada por tarifa propia', [
                        'cotizacion_id' => $cotizacion->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $telefono = $cliente?->telefono ?: $cliente?->usuario?->telefono;
            if ($telefono) {
                app(WhatsAppService::class)->enviarTexto(
                    (int) $cotizacion->empresa_id,
                    $telefono,
                    "SIGESGA: Tu cotización {$cotizacion->folio} fue actualizada por ajuste de tarifa. Nuevo total: \${$totalFmt} MXN. Revísala en tu portal.",
                    true,
                    $cliente?->nombre ?: 'Cliente'
                );
            }
        }

        return $actualizadas;
    }

    public function destroy($id)
    {
        $tarifa = TarifasEmpresa::where('empresa_id', auth()->user()->empresa_id)->findOrFail($id);

        DB::transaction(function () use ($tarifa) {
            Auditoria::registrar($tarifa);
            $tarifa->delete();
        });

        return redirect()->route('panel.tarifas-propias.index')
            ->with('success', 'Tarifa eliminada físicamente de forma correcta.');
    }
}
