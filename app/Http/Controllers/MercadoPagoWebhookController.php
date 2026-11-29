<?php

namespace App\Http\Controllers;

use App\Models\PagoCotizacionIntento;
use App\Services\MercadoPagoService;
use App\Services\PagoCotizacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class MercadoPagoWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $referencia,
        MercadoPagoService $mercadoPago,
        PagoCotizacionService $pagos
    ) {
        $intento = PagoCotizacionIntento::where('referencia', $referencia)->first();
        if (!$intento) {
            return response('', 404);
        }

        $config = MercadoPagoService::obtenerConfigMercadoPago((int) $intento->empresa_id);
        $secret = (string) ($config['webhook_secret'] ?? '');
        if ($secret === '') {
            Log::warning('Mercado Pago webhook secret missing', [
                'referencia' => $referencia,
                'cotizacion_id' => $intento->cotizacion_id,
                'empresa_id' => $intento->empresa_id,
                'intento_id' => $intento->id,
            ]);

            return response('', 503);
        }

        $rawDataId = $request->query('data.id')
            ?? $request->query('data_id')
            ?? data_get($request->all(), 'data.id');
        $dataId = is_scalar($rawDataId) ? trim((string) $rawDataId) : '';

        $firmaValida = $mercadoPago->firmaWebhookValida(
            (string) $request->header('x-signature', ''),
            (string) $request->header('x-request-id', ''),
            $dataId,
            $secret
        );

        if (!$firmaValida) {
            Log::warning('Mercado Pago webhook signature invalid', [
                'referencia' => $referencia,
                'cotizacion_id' => $intento->cotizacion_id,
                'empresa_id' => $intento->empresa_id,
                'intento_id' => $intento->id,
                'payment_id' => $dataId !== '' ? $dataId : null,
            ]);

            return response('', 401);
        }

        $rawTipo = $request->query('type')
            ?: $request->query('topic')
            ?: $request->input('type')
            ?: $request->input('topic');
        $tipo = is_scalar($rawTipo) ? strtolower(trim((string) $rawTipo)) : '';

        if ($tipo !== '' && $tipo !== 'payment') {
            return response('', 200);
        }

        if ($dataId === '' || !ctype_digit($dataId)) {
            return response('', 400);
        }

        try {
            $pagoMp = $mercadoPago->consultarPago($intento, $dataId);

            if (!$mercadoPago->pagoCorrespondeAlIntento($intento, $pagoMp)) {
                $pagos->marcarInconsistencia(
                    $intento,
                    'La referencia, el monto, la moneda o el entorno del pago no coinciden.'
                );

                return response('', 200);
            }

            if (($pagoMp['status'] ?? null) === 'approved') {
                $pagos->confirmar($intento, $pagoMp, notificarAlFinalizar: true);
            } else {
                $pagos->registrarNoAprobado($intento, $pagoMp);
            }

            Log::info('Mercado Pago webhook processed', [
                'referencia' => $referencia,
                'cotizacion_id' => $intento->cotizacion_id,
                'empresa_id' => $intento->empresa_id,
                'payment_id' => $dataId,
                'status' => $pagoMp['status'] ?? null,
            ]);

            return response('', 200);
        } catch (Throwable $exception) {
            Log::error('Error al procesar webhook de Mercado Pago', [
                'referencia' => $referencia,
                'cotizacion_id' => $intento->cotizacion_id,
                'empresa_id' => $intento->empresa_id,
                'intento_id' => $intento->id,
                'payment_id' => $dataId,
                'error' => $exception->getMessage(),
            ]);

            return response('', 500);
        }
    }
}
