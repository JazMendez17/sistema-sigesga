<?php

// Controlador del dashboard principal

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Cotizacione;
use App\Models\Servicio;
use App\Models\Cliente;
use App\Models\Operadore;
use App\Models\Factura;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DashboardController extends Controller
{
    // Mostrar dashboard con KPIs según rol del usuario
    public function index()
    {
        $user = Auth::user();
        $empresaId = $user->empresa_id;

        $data = ['role' => $user->rol];

        if (in_array($user->rol, ['superadmin', 'admin', 'cotizador'], true)) {
            $data['kpis'] = [
                ['title' => 'Cotizaciones Pendientes', 'value' => (string) Cotizacione::where('empresa_id', $empresaId)->where('estatus', 'pendiente')->count(), 'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01', 'color' => '#4F46E5'],
                ['title' => 'Servicios Activos', 'value' => (string) Servicio::where('empresa_id', $empresaId)->whereIn('estado', ['asignado', 'inicio_servicio', 'en_sitio_origen', 'salida_destino', 'en_destino'])->count(), 'icon' => 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4', 'color' => '#059669'],
                ['title' => 'Operadores Disponibles', 'value' => (string) Operadore::where('empresa_id', $empresaId)->where('disponible', true)->count(), 'icon' => 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197m13.5-9a2.5 2.5 0 11-5 0 2.5 2.5 0 015 0z', 'color' => '#D97706'],
                ['title' => 'Ingresos del Mes', 'value' => '$' . number_format(Servicio::where('empresa_id', $empresaId)
                    ->whereYear('created_at', now()->year)
                    ->whereMonth('created_at', now()->month)
                    ->where('estado', '!=', 'cancelado')
                    ->sum('costo_final_real'), 2), 'icon' => 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z', 'color' => '#7C3AED'],
            ];

            // Registros de cotizaciones por periodo: día, semana y mes
            $diasEs = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
            $mesesEs = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

            $registrosPorDia = collect(range(0, 6))->map(function ($i) use ($empresaId, $diasEs) {
                $d = now()->startOfWeek()->addDays($i);

                return [
                    'label' => $diasEs[$d->dayOfWeek],
                    'sub' => $d->format('d/m'),
                    'count' => $d->gt(now()) ? 0 : Cotizacione::where('empresa_id', $empresaId)
                        ->whereDate('created_at', $d)
                        ->count(),
                ];
            });
            $maxCount = max($registrosPorDia->max('count'), 1);
            $data['registrosPorDia'] = $registrosPorDia->map(fn ($r) => [
                'label' => $r['label'],
                'sub' => $r['sub'],
                'count' => $r['count'],
                'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
            ])->values();

            $registrosPorSemana = collect(range(3, 0))->map(function ($i) use ($empresaId) {
                $inicio = now()->subWeeks($i)->startOfWeek();
                $fin = now()->subWeeks($i)->endOfWeek();
                $count = Cotizacione::where('empresa_id', $empresaId)
                    ->whereBetween('created_at', [$inicio, $fin])
                    ->count();

                return [
                    'label' => 'Sem ' . (4 - $i),
                    'sub' => $inicio->format('d/m') . ' - ' . $fin->format('d/m'),
                    'count' => $count,
                ];
            });
            $maxCount = max($registrosPorSemana->max('count'), 1);
            $data['registrosPorSemana'] = $registrosPorSemana->map(fn ($r) => [
                'label' => $r['label'],
                'sub' => $r['sub'],
                'count' => $r['count'],
                'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
            ])->values();

            $registrosPorMes = collect(range(5, 0))->map(function ($i) use ($empresaId, $mesesEs) {
                $inicio = now()->subMonths($i)->startOfMonth();
                $fin = now()->subMonths($i)->endOfMonth();
                $count = Cotizacione::where('empresa_id', $empresaId)
                    ->whereBetween('created_at', [$inicio, $fin])
                    ->count();

                return ['label' => $mesesEs[$inicio->month - 1], 'sub' => $inicio->format('m/Y'), 'count' => $count];
            });
            $maxCount = max($registrosPorMes->max('count'), 1);
            $data['registrosPorMes'] = $registrosPorMes->map(fn ($r) => [
                'label' => $r['label'],
                'sub' => $r['sub'],
                'count' => $r['count'],
                'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
            ])->values();

            // Facturas terminadas (vigentes) por periodo: día, semana y mes (admin y cotizador)
            if (in_array($user->rol, ['superadmin', 'admin', 'cotizador'], true)) {
                $facturasPorDia = collect(range(0, 6))->map(function ($i) use ($empresaId, $diasEs) {
                    $d = now()->startOfWeek()->addDays($i);
                    $stats = $d->gt(now())
                        ? ['count' => 0, 'monto' => 0]
                        : Factura::where('empresa_id', $empresaId)
                            ->where('estatus', 'vigente')
                            ->whereDate('created_at', $d)
                            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total), 0) as monto')
                            ->first()
                            ->toArray();

                    return [
                        'label' => $diasEs[$d->dayOfWeek],
                        'sub' => $d->format('d/m'),
                        'count' => (int) $stats['count'],
                        'monto' => (float) $stats['monto'],
                    ];
                });
                $maxCount = max($facturasPorDia->max('count'), 1);
                $data['facturasPorDia'] = $facturasPorDia->map(fn ($r) => $r + [
                    'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
                ])->values();

                $facturasPorSemana = collect(range(3, 0))->map(function ($i) use ($empresaId) {
                    $inicio = now()->subWeeks($i)->startOfWeek();
                    $fin = now()->subWeeks($i)->endOfWeek();
                    $stats = Factura::where('empresa_id', $empresaId)
                        ->where('estatus', 'vigente')
                        ->whereBetween('created_at', [$inicio, $fin])
                        ->selectRaw('COUNT(*) as count, COALESCE(SUM(total), 0) as monto')
                        ->first()
                        ->toArray();

                    return [
                        'label' => 'Sem ' . (4 - $i),
                        'sub' => $inicio->format('d/m') . ' - ' . $fin->format('d/m'),
                        'count' => (int) $stats['count'],
                        'monto' => (float) $stats['monto'],
                    ];
                });
                $maxCount = max($facturasPorSemana->max('count'), 1);
                $data['facturasPorSemana'] = $facturasPorSemana->map(fn ($r) => $r + [
                    'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
                ])->values();

                $facturasPorMes = collect(range(5, 0))->map(function ($i) use ($empresaId, $mesesEs) {
                    $inicio = now()->subMonths($i)->startOfMonth();
                    $fin = now()->subMonths($i)->endOfMonth();
                    $stats = Factura::where('empresa_id', $empresaId)
                        ->where('estatus', 'vigente')
                        ->whereBetween('created_at', [$inicio, $fin])
                        ->selectRaw('COUNT(*) as count, COALESCE(SUM(total), 0) as monto')
                        ->first()
                        ->toArray();

                    return [
                        'label' => $mesesEs[$inicio->month - 1],
                        'sub' => $inicio->format('m/Y'),
                        'count' => (int) $stats['count'],
                        'monto' => (float) $stats['monto'],
                    ];
                });
                $maxCount = max($facturasPorMes->max('count'), 1);
                $data['facturasPorMes'] = $facturasPorMes->map(fn ($r) => $r + [
                    'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
                ])->values();
            }

            $totalServicios = Servicio::where('empresa_id', $empresaId)
                ->whereNotIn('estado', ['cancelado', 'solicitud_cancelacion'])
                ->count();
            $serviciosCompletados = Servicio::where('empresa_id', $empresaId)->where('estado', 'finalizado')->count();
            $data['eficiencia'] = $totalServicios > 0 ? round(($serviciosCompletados / $totalServicios) * 100) : 0;

            $data['resumenOperacion'] = [
                'asignados' => Servicio::where('empresa_id', $empresaId)->where('estado', 'asignado')->count(),
                'enTransito' => Servicio::where('empresa_id', $empresaId)->whereIn('estado', ['inicio_servicio', 'en_sitio_origen', 'salida_destino', 'en_destino'])->count(),
                'finalizados' => Servicio::where('empresa_id', $empresaId)->where('estado', 'finalizado')->count(),
            ];

            // Modo demostración: datos de ejemplo para visualizar las gráficas
            if (config('app.charts_demo_data', false)) {
                $demo = $this->registrosDemo();
                $data['registrosPorDia'] = $demo['dia'];
                $data['registrosPorSemana'] = $demo['semana'];
                $data['registrosPorMes'] = $demo['mes'];
                $data['eficiencia'] = 87;
                $data['resumenOperacion'] = ['asignados' => 4, 'enTransito' => 6, 'finalizados' => 18];
                $data['demoData'] = true;

                $demoFacturas = $this->facturasDemo();
                $data['facturasPorDia'] = $demoFacturas['dia'];
                $data['facturasPorSemana'] = $demoFacturas['semana'];
                $data['facturasPorMes'] = $demoFacturas['mes'];
            }

            $data['recentActivity'] = collect();
            $cotizaciones = Cotizacione::with('cliente', 'tipoServicio')->where('empresa_id', $empresaId)->latest()->take(5)->get();
            $servicios = Servicio::with('cotizacion.cliente', 'cotizacion.tipoServicio')->where('empresa_id', $empresaId)->latest()->take(5)->get();

            $items = collect();
            foreach ($cotizaciones as $c) {
                $items->push([
                    'id' => $c->id,
                    'type' => 'cotizacion',
                    'title' => 'Cotización #' . ($c->folio ?? str_pad((string) $c->id, 5, '0', STR_PAD_LEFT)),
                    'description' => ($c->cliente?->nombre ?? '—') . ' — ' . ($c->tipoServicio?->nombre ?? '—'),
                    'time' => $c->created_at?->locale('es')->diffForHumans() ?? '—',
                    'status' => $c->estatus ?? 'pendiente',
                    '_ts' => $c->created_at?->timestamp ?? 0,
                ]);
            }
            foreach ($servicios as $s) {
                $items->push([
                    'id' => $s->id,
                    'type' => 'servicio',
                    'title' => 'Servicio #' . str_pad((string) $s->id, 5, '0', STR_PAD_LEFT),
                    'description' => ($s->cotizacion?->cliente?->nombre ?? '—') . ' — ' . ($s->cotizacion?->tipoServicio?->nombre ?? '—'),
                    'time' => $s->created_at?->locale('es')->diffForHumans() ?? '—',
                    'status' => $s->estado ?? 'pendiente',
                    '_ts' => $s->created_at?->timestamp ?? 0,
                ]);
            }
            $data['recentActivity'] = $items->sortByDesc('_ts')->take(5)->values()
                ->map(function ($item) {
                    unset($item['_ts']);
                    $item['key'] = $item['type'] . '-' . $item['id'];
                    return $item;
                });
        }

        if ($user->rol === 'operador') {
            $operador = $user->empleado_id
                ? Operadore::where('empresa_id', $empresaId)
                    ->where('empleado_id', $user->empleado_id)
                    ->first()
                : null;

            $data['disponible'] = $operador?->disponible ?? null;
            $data['tieneOperador'] = (bool) $operador;

            if ($operador) {
                $estadosActivos = ['asignado', 'inicio_servicio', 'en_sitio_origen', 'salida_destino', 'en_destino'];

                $queryOperador = Servicio::with(['cotizacion.cliente', 'cotizacion.tipoServicio', 'unidad'])
                    ->where('empresa_id', $empresaId)
                    ->where('operador_id', $operador->id);

                $activosCount = (clone $queryOperador)->whereIn('estado', $estadosActivos)->count();
                $hoyCount = (clone $queryOperador)->whereDate('created_at', today())->count();
                $mesCount = (clone $queryOperador)
                    ->where('estado', 'finalizado')
                    ->whereBetween('updated_at', [now()->startOfMonth(), now()->endOfMonth()])
                    ->count();
                $totalCompletados = (clone $queryOperador)->where('estado', 'finalizado')->count();
                $totalNoCancelados = (clone $queryOperador)
                    ->whereNotIn('estado', ['cancelado', 'solicitud_cancelacion'])
                    ->count();

                $data['eficiencia'] = $totalNoCancelados > 0
                    ? (int) round(($totalCompletados / $totalNoCancelados) * 100)
                    : 100;

                $data['kpis'] = [
                    [
                        'title' => 'Servicios Activos',
                        'value' => (string) $activosCount,
                        'icon' => 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4',
                        'color' => '#4F46E5',
                    ],
                    [
                        'title' => 'Servicios Hoy',
                        'value' => (string) $hoyCount,
                        'icon' => 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z',
                        'color' => '#0284C7',
                    ],
                    [
                        'title' => 'Finalizados (Mes)',
                        'value' => (string) $mesCount,
                        'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z',
                        'color' => '#059669',
                    ],
                    [
                        'title' => 'Total Completados',
                        'value' => (string) $totalCompletados,
                        'icon' => 'M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.197-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.784-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z',
                        'color' => '#D97706',
                    ],
                ];

                $data['serviciosHoy'] = (clone $queryOperador)
                    ->orderByRaw("CASE WHEN estado IN ('asignado','inicio_servicio','en_sitio_origen','salida_destino','en_destino') THEN 0 ELSE 1 END")
                    ->orderByDesc('created_at')
                    ->take(6)
                    ->get()
                    ->map(fn ($s) => [
                        'id' => $s->id,
                        'folio' => 'SVC-' . str_pad((string) $s->id, 5, '0', STR_PAD_LEFT),
                        'cliente' => $s->cotizacion?->cliente?->nombre ?? '—',
                        'tipo' => $s->cotizacion?->tipoServicio?->nombre ?? 'Asistencia vial',
                        'origen' => $s->cotizacion?->origen_direccion ?? '—',
                        'destino' => $s->cotizacion?->destino_direccion ?? '—',
                        'ruta' => 'SVC-' . str_pad((string) $s->id, 5, '0', STR_PAD_LEFT) . ' • ' . ($s->cotizacion?->origen_direccion ?? '—') . ' → ' . ($s->cotizacion?->destino_direccion ?? '—'),
                        'horario' => $s->created_at?->format('d/m H:i') ?? '—',
                        'status' => $s->estado ?? 'asignado',
                    ]);

                $siguiente = (clone $queryOperador)
                    ->whereIn('estado', $estadosActivos)
                    ->orderBy('created_at')
                    ->first();

                $mapsUrl = null;
                if ($siguiente?->cotizacion) {
                    $cot = $siguiente->cotizacion;
                    $origenParam = ($cot->origen_lat && $cot->origen_lng)
                        ? "{$cot->origen_lat},{$cot->origen_lng}"
                        : ($cot->origen_direccion ?? '');
                    $destinoParam = ($cot->destino_lat && $cot->destino_lng)
                        ? "{$cot->destino_lat},{$cot->destino_lng}"
                        : ($cot->destino_direccion ?? '');
                    if ($origenParam !== '' && $destinoParam !== '') {
                        $mapsUrl = 'https://www.google.com/maps/dir/?api=1&origin=' . urlencode($origenParam) . '&destination=' . urlencode($destinoParam) . '&travelmode=driving';
                    } elseif ($destinoParam !== '') {
                        $mapsUrl = 'https://www.google.com/maps/search/?api=1&query=' . urlencode($destinoParam);
                    }
                }

                $data['siguienteServicio'] = $siguiente ? [
                    'id' => $siguiente->id,
                    'folio' => 'SVC-' . str_pad((string) $siguiente->id, 5, '0', STR_PAD_LEFT),
                    'cliente' => $siguiente->cotizacion?->cliente?->nombre ?? '—',
                    'tipo' => $siguiente->cotizacion?->tipoServicio?->nombre ?? 'Asistencia vial',
                    'origen' => $siguiente->cotizacion?->origen_direccion ?? '—',
                    'destino' => $siguiente->cotizacion?->destino_direccion ?? '—',
                    'unidad' => $siguiente->unidad ? trim(($siguiente->unidad->numero_economico ?? '') . ' · ' . ($siguiente->unidad->placas ?? '')) : '—',
                    'status' => $siguiente->estado ?? 'asignado',
                    'inicio' => $siguiente->created_at?->format('d/m/Y H:i'),
                    'maps_url' => $mapsUrl,
                ] : null;
            } else {
                $data['kpis'] = [];
                $data['serviciosHoy'] = [];
                $data['siguienteServicio'] = null;
            }
        }

        if ($user->rol === 'cliente') {
            $cliente = Cliente::where('empresa_id', $empresaId)
                ->where('usuario_id', $user->id)
                ->first();

            if (!$cliente) {
                $data['historialCliente'] = [];
                $data['cotizacionesCliente'] = [];
                $data['facturasCliente'] = [];
            } else {
                $clienteId = $cliente->id;

                $data['historialCliente'] = Servicio::with('cotizacion.tipoServicio', 'calificacionesServicio')
                    ->where('empresa_id', $empresaId)
                    ->whereHas('cotizacion', fn ($q) => $q->where('empresa_id', $empresaId)->where('cliente_id', $clienteId))
                    ->latest()
                    ->take(5)
                    ->get()
                    ->map(fn ($s) => [
                        'id' => $s->id,
                        'servicio' => $s->cotizacion?->tipoServicio?->nombre ?? 'Transporte',
                        'fecha' => $s->created_at?->format('d M Y'),
                        'status' => $s->estado ?? 'finalizado',
                        'monto' => '$' . number_format($s->costo_final_real ?? $s->cotizacion?->costo_total ?? 0, 2),
                        'evaluado' => (bool) $s->calificacionesServicio,
                    ]);

                $data['cotizacionesCliente'] = Cotizacione::with('tipoServicio')
                    ->where('empresa_id', $empresaId)
                    ->where('cliente_id', $clienteId)
                    ->latest()->take(5)->get()
                    ->map(fn ($c) => [
                        'id' => $c->id,
                        'folio' => $c->folio ?? 'COT-' . str_pad((string) $c->id, 5, '0', STR_PAD_LEFT),
                        'tipo' => $c->tipoServicio?->nombre ?? '—',
                        'estatus' => $c->estatus,
                        'fecha' => $c->created_at?->format('d/m/Y'),
                        'total' => '$' . number_format($c->costo_total ?? 0, 2),
                    ]);

                $data['facturasCliente'] = Factura::where('empresa_id', $empresaId)
                    ->where('cliente_id', $clienteId)
                    ->latest()->take(5)->get()
                    ->map(fn ($f) => [
                        'id' => $f->id,
                        'folio' => $f->folio_factura,
                        'total' => '$' . number_format($f->total ?? 0, 2),
                        'estatus' => $f->estatus,
                        'fecha' => $f->created_at?->format('d/m/Y'),
                    ]);
            }
        }

        return Inertia::render('Panel/Dashboard/Index', $data);
    }

    // Genera datos de ejemplo para visualizar las gráficas del dashboard
    protected function registrosDemo(): array
    {
        $diasEs = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        $mesesEs = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

        $serie = function ($items) {
            $maxCount = max(collect($items)->max('count'), 1);
            return collect($items)->map(fn ($r) => $r + [
                'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
            ])->values();
        };

        $inicioSemana = now()->startOfWeek();
        $conteosDia = [3, 5, 2, 4, 6, 1, 3];
        $dia = collect(range(0, 6))->map(function ($i) use ($inicioSemana, $diasEs, $conteosDia) {
            $d = $inicioSemana->copy()->addDays($i);
            return ['label' => $diasEs[$d->dayOfWeek], 'sub' => $d->format('d/m'), 'count' => $conteosDia[$i]];
        });

        $conteosSemana = [8, 12, 6, 10];
        $semana = collect(range(3, 0))->map(function ($i) use ($conteosSemana) {
            $inicio = now()->subWeeks($i)->startOfWeek();
            $fin = now()->subWeeks($i)->endOfWeek();
            return [
                'label' => 'Sem ' . (4 - $i),
                'sub' => $inicio->format('d/m') . ' - ' . $fin->format('d/m'),
                'count' => $conteosSemana[3 - $i],
            ];
        });

        $conteosMes = [12, 9, 15, 7, 18, 11];
        $mes = collect(range(5, 0))->map(function ($i) use ($mesesEs, $conteosMes) {
            $inicio = now()->subMonths($i)->startOfMonth();
            return ['label' => $mesesEs[$inicio->month - 1], 'sub' => $inicio->format('m/Y'), 'count' => $conteosMes[5 - $i]];
        });

        return [
            'dia' => $serie($dia),
            'semana' => $serie($semana),
            'mes' => $serie($mes),
        ];
    }

    // Genera datos de ejemplo para la gráfica de facturación
    protected function facturasDemo(): array
    {
        $diasEs = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        $mesesEs = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

        $serie = function ($items) {
            $maxCount = max(collect($items)->max('count'), 1);
            return collect($items)->map(fn ($r) => $r + [
                'height' => $r['count'] > 0 ? round(($r['count'] / $maxCount) * 100) : 0,
            ])->values();
        };

        $inicioSemana = now()->startOfWeek();
        $conteosDia = [1, 2, 1, 3, 2, 0, 1];
        $montosDia = [1520, 3240, 980, 4580, 2760, 0, 1210];
        $dia = collect(range(0, 6))->map(function ($i) use ($inicioSemana, $diasEs, $conteosDia, $montosDia) {
            $d = $inicioSemana->copy()->addDays($i);
            return ['label' => $diasEs[$d->dayOfWeek], 'sub' => $d->format('d/m'), 'count' => $conteosDia[$i], 'monto' => $montosDia[$i]];
        });

        $conteosSemana = [4, 6, 3, 5];
        $montosSemana = [8560, 12480, 6240, 9870];
        $semana = collect(range(3, 0))->map(function ($i) use ($conteosSemana, $montosSemana) {
            $inicio = now()->subWeeks($i)->startOfWeek();
            $fin = now()->subWeeks($i)->endOfWeek();
            return [
                'label' => 'Sem ' . (4 - $i),
                'sub' => $inicio->format('d/m') . ' - ' . $fin->format('d/m'),
                'count' => $conteosSemana[3 - $i],
                'monto' => $montosSemana[3 - $i],
            ];
        });

        $conteosMes = [6, 4, 8, 3, 9, 5];
        $montosMes = [14520, 9280, 18740, 7340, 21360, 11890];
        $mes = collect(range(5, 0))->map(function ($i) use ($mesesEs, $conteosMes, $montosMes) {
            $inicio = now()->subMonths($i)->startOfMonth();
            return ['label' => $mesesEs[$inicio->month - 1], 'sub' => $inicio->format('m/Y'), 'count' => $conteosMes[5 - $i], 'monto' => $montosMes[5 - $i]];
        });

        return [
            'dia' => $serie($dia),
            'semana' => $serie($semana),
            'mes' => $serie($mes),
        ];
    }
}
