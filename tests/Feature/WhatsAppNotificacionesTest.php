<?php

namespace Tests\Feature;

use App\Models\CatalogoServicio;
use App\Models\Cliente;
use App\Models\Cotizacione;
use App\Models\Empleado;
use App\Models\Empresa;
use App\Models\EmpresaIntegracione;
use App\Models\Notificacione;
use App\Models\Operadore;
use App\Models\Servicio;
use App\Models\Unidade;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WhatsAppNotificacionesTest extends TestCase
{
    use DatabaseMigrations;

    private Empresa $empresa;
    private Usuario $superadmin;
    private const PHONE_NUMBER_ID = '1412221008643552';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();

        $this->empresa = Empresa::create([
            'nombre' => 'Grúas SIGESGA',
            'siglas' => 'SGS',
            'email_contacto' => 'contacto@sigesga.test',
        ]);

        $this->superadmin = Usuario::factory()->superadmin()->create([
            'empresa_id' => $this->empresa->id,
            'telefono' => '5511223344',
        ]);

        EmpresaIntegracione::create([
            'empresa_id' => $this->empresa->id,
            'proveedor' => 'whatsapp',
            'api_key' => 'EAAG-TEST-META-TOKEN',
            'configuracion_json' => [
                'telefono' => '525511223344',
                'phone_number_id' => self::PHONE_NUMBER_ID,
                'waba_id' => '1607800507139057',
            ],
            'activo' => true,
        ]);
    }

    public function test_notificacion_sistema_se_replica_automaticamente_a_whatsapp(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/' . self::PHONE_NUMBER_ID . '/messages' => Http::response([
                'messages' => [['id' => 'wamid.TEST001']],
            ], 200),
        ]);

        $notificacion = Notificacione::create([
            'empresa_id' => $this->empresa->id,
            'usuario_id' => $this->superadmin->id,
            'mensaje' => 'Nueva solicitud de servicio registrada.',
            'canal' => 'sistema_push',
            'estado' => 'pendiente',
        ]);

        $this->assertSame('wamid.TEST001', $notificacion->fresh()->proveedor_mensaje_id);
        $this->assertSame(1, (int) $notificacion->fresh()->intentos_envio);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['to'] === '525511223344'
                && $data['type'] === 'text'
                && str_contains($data['text']['body'], 'Nueva solicitud de servicio registrada.');
        });
    }

    public function test_recuperacion_de_contrasena_y_codigo_de_desbloqueo_se_envian_por_whatsapp(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/' . self::PHONE_NUMBER_ID . '/messages' => Http::response([
                'messages' => [['id' => 'wamid.AUTH001']],
            ], 200),
        ]);

        $usuario = Usuario::factory()->create([
            'empresa_id' => $this->empresa->id,
            'rol' => 'cliente',
            'telefono' => '5599887766',
            'cuenta_bloqueada' => true,
            'bloqueo_administrativo' => false,
        ]);

        // 1. Recuperación de contraseña
        $usuario->sendPasswordResetNotification('token-prueba-123');

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['to'] === '525599887766'
                && str_contains($data['text']['body'], 'Recuperación de contraseña')
                && str_contains($data['text']['body'], 'token-prueba-123');
        });

        // 2. Reenvío de código de desbloqueo
        $this->post(route('unlock.reenviar'), ['email' => $usuario->email])
            ->assertSessionHas('success');

        $codigoGenerado = $usuario->fresh()->codigo_desbloqueo;
        $this->assertNotNull($codigoGenerado);

        Http::assertSent(function (Request $request) use ($codigoGenerado) {
            $data = $request->data();

            return $data['to'] === '525599887766'
                && str_contains($data['text']['body'], $codigoGenerado);
        });
    }

    public function test_asignacion_de_servicio_envia_ruta_de_google_maps_al_operador_sin_duplicar(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/' . self::PHONE_NUMBER_ID . '/messages' => Http::response([
                'messages' => [['id' => 'wamid.ROUTE001']],
            ], 200),
        ]);

        $catalogo = CatalogoServicio::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Grúa Plataforma',
            'activo' => true,
        ]);

        $empleado = Empleado::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Juan',
            'apellido_paterno' => 'Pérez',
            'telefono' => '5544332211',
            'puesto' => 'Operador',
        ]);

        $usuarioOperador = Usuario::factory()->create([
            'empresa_id' => $this->empresa->id,
            'empleado_id' => $empleado->id,
            'rol' => 'operador',
            'telefono' => '5544332211',
        ]);

        $operador = Operadore::create([
            'empresa_id' => $this->empresa->id,
            'empleado_id' => $empleado->id,
            'tipo_licencia' => 'Federal',
            'numero_licencia' => 'LIC-001',
            'fecha_expedicion' => now()->subYear(),
            'fecha_vigencia' => now()->addYear(),
            'disponible' => true,
        ]);

        $unidad = Unidade::create([
            'empresa_id' => $this->empresa->id,
            'numero_economico' => 'G-01',
            'tipo' => 'plataforma',
            'marca' => 'Ford',
            'modelo' => 'F-450',
            'anio' => 2024,
            'placas' => 'ABC-123',
            'activo' => true,
        ]);

        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'María López',
            'telefono' => '5577665544',
            'tipo_cliente' => 'persona_fisica',
            'nacionalidad' => 'Mexicana',
        ]);

        $cotizacion = Cotizacione::create([
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $cliente->id,
            'tipo_servicio_id' => $catalogo->id,
            'folio' => 'COT-RUTA-01',
            'origen_direccion' => 'Av. Reforma 100, CDMX',
            'origen_lat' => 19.4326,
            'origen_lng' => -99.1332,
            'destino_direccion' => 'Periférico Sur 4000, CDMX',
            'destino_lat' => 19.3028,
            'destino_lng' => -99.1890,
            'distancia_km' => 18.5,
            'tiempo_estimado_minutos' => 35,
            'costo_banderazo' => 500,
            'costo_km' => 25,
            'costo_total' => 1200,
            'estatus' => 'aprobado',
        ]);

        $this->actingAs($this->superadmin);

        Servicio::create([
            'empresa_id' => $this->empresa->id,
            'cotizacion_id' => $cotizacion->id,
            'operador_id' => $operador->id,
            'unidad_id' => $unidad->id,
            'estado' => 'asignado',
            'costo_final_real' => 1200,
        ]);

        $mensajesOperador = collect(Http::recorded())
            ->filter(fn ($pair) => ($pair[0]->data()['to'] ?? null) === '525544332211')
            ->values();

        // Debe llegar 1 solo mensaje al operador (no duplicado) y contener la ruta de Google Maps
        $this->assertCount(1, $mensajesOperador);
        $body = $mensajesOperador[0][0]->data()['text']['body'];
        $this->assertStringContainsString('Av. Reforma 100, CDMX', $body);
        $this->assertStringContainsString('Periférico Sur 4000, CDMX', $body);
        $this->assertStringContainsString('https://www.google.com/maps/dir/?', $body);
        $this->assertStringContainsString('19.4326', $body);
        $this->assertStringContainsString('19.3028', $body);
    }

    public function test_factura_se_envia_con_pdf_adjunto_por_whatsapp_y_probar_conexion_funciona(): void
    {
        Http::fake([
            'https://graph.facebook.com/v21.0/' . self::PHONE_NUMBER_ID . '/media' => Http::response([
                'id' => 'media-pdf-999',
            ], 200),
            'https://graph.facebook.com/v21.0/' . self::PHONE_NUMBER_ID . '/messages' => Http::response([
                'messages' => [['id' => 'wamid.DOC001']],
            ], 200),
        ]);

        // 1. Prueba de conexión desde Super Admin → Integraciones
        $this->actingAs($this->superadmin)
            ->post(route('panel.integraciones.whatsapp.probar'), [
                'telefono_prueba' => '5511223344',
            ])
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && ($request->data()['to'] ?? null) === '525511223344'
            && str_contains($request->data()['text']['body'] ?? '', 'Prueba de conexión'));

        // 2. Factura con PDF adjunto
        $catalogo = CatalogoServicio::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Grúa Plataforma',
            'activo' => true,
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Carlos Factura',
            'email' => 'carlos@factura.test',
            'telefono' => '5588776655',
            'tipo_cliente' => 'persona_fisica',
            'nacionalidad' => 'Mexicana',
        ]);
        $cotizacion = Cotizacione::create([
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $cliente->id,
            'tipo_servicio_id' => $catalogo->id,
            'folio' => 'COT-FAC-01',
            'origen_direccion' => 'Origen',
            'destino_direccion' => 'Destino',
            'distancia_km' => 10,
            'costo_banderazo' => 500,
            'costo_km' => 20,
            'subtotal' => 700,
            'monto_iva' => 112,
            'costo_total' => 812,
            'estatus' => 'aprobado',
        ]);
        $empleadoFac = Empleado::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Chofer',
            'telefono' => '5512340000',
            'puesto' => 'Operador',
        ]);
        $operadorFac = Operadore::create([
            'empresa_id' => $this->empresa->id,
            'empleado_id' => $empleadoFac->id,
            'tipo_licencia' => 'Federal',
            'numero_licencia' => 'LIC-FAC-01',
            'fecha_expedicion' => now()->subYear(),
            'fecha_vigencia' => now()->addYear(),
            'disponible' => true,
        ]);
        $unidadFac = Unidade::create([
            'empresa_id' => $this->empresa->id,
            'numero_economico' => 'G-02',
            'tipo' => 'plataforma',
            'marca' => 'Ford',
            'modelo' => 'F-550',
            'anio' => 2024,
            'placas' => 'XYZ-789',
            'activo' => true,
        ]);
        $servicio = Servicio::create([
            'empresa_id' => $this->empresa->id,
            'cotizacion_id' => $cotizacion->id,
            'operador_id' => $operadorFac->id,
            'unidad_id' => $unidadFac->id,
            'estado' => 'finalizado',
            'costo_final_real' => 812,
        ]);

        $this->actingAs($this->superadmin)
            ->post(route('panel.facturacion.store'), [
                'servicio_id' => $servicio->id,
                'correo_envio_factura' => 'carlos@factura.test',
            ])
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/media'));
        Http::assertSent(function (Request $request) {
            if (!str_ends_with($request->url(), '/messages')) {
                return false;
            }
            $data = $request->data();

            return ($data['to'] ?? null) === '525588776655'
                && ($data['type'] ?? null) === 'document'
                && ($data['document']['id'] ?? null) === 'media-pdf-999'
                && str_ends_with($data['document']['filename'] ?? '', '.pdf');
        });
    }

    public function test_envio_usa_plantilla_aprobada_y_sanitiza_saltos_de_linea_cuando_esta_configurada(): void
    {
        EmpresaIntegracione::where('empresa_id', $this->empresa->id)
            ->where('proveedor', 'whatsapp')
            ->update([
                'configuracion_json' => [
                    'telefono' => '525511223344',
                    'phone_number_id' => self::PHONE_NUMBER_ID,
                    'template_name' => 'aviso_servicio_sigesga',
                ],
            ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/' . self::PHONE_NUMBER_ID . '/messages' => Http::response([
                'messages' => [['id' => 'wamid.TPL001']],
            ], 200),
        ]);

        $res = app(\App\Services\WhatsAppService::class)->enviarTextoDetallado(
            $this->empresa->id,
            '5610350276',
            "Línea 1\nLínea 2\tcon   espacios",
            true,
            'David Operador'
        );

        $this->assertTrue($res['ok']);
        Http::assertSent(function (Request $request) {
            $data = $request->data();
            $params = $data['template']['components'][0]['parameters'] ?? [];

            return ($data['type'] ?? null) === 'template'
                && ($data['template']['name'] ?? null) === 'aviso_servicio_sigesga'
                && ($data['template']['language']['code'] ?? null) === 'es_MX'
                && ($params[0]['text'] ?? null) === 'David Operador'
                && ($params[1]['text'] ?? null) === 'Línea 1 · Línea 2 · con espacios';
        });
    }
}
