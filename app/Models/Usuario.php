<?php

namespace App\Models;

use App\Services\WhatsAppService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;

// Modelo de Usuario
class Usuario extends Authenticatable
{
    use HasApiTokens, Notifiable, HasFactory;

    protected $table = 'usuarios';

    protected $fillable = [
        'empresa_id',
        'empleado_id',
        'name',
        'email',
        'email_verified_at',
        'telefono',
        'password',
        'debe_cambiar_password',
        'foto',
        'password_reset_token',
        'password_reset_expires_at',
        'rol',
        'intentos_fallidos',
        'cuenta_bloqueada',
        'bloqueo_administrativo',
        'codigo_desbloqueo',
        'codigo_desbloqueo_expira',
        'bloqueada_en',
        'desbloqueada_por',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'codigo_desbloqueo',
        'codigo_desbloqueo_expira',
        'password_reset_token',
        'password_reset_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'password_reset_expires_at' => 'datetime',
            'bloqueada_en' => 'datetime',
            'codigo_desbloqueo_expira' => 'datetime',
            'cuenta_bloqueada' => 'boolean',
            'bloqueo_administrativo' => 'boolean',
            'debe_cambiar_password' => 'boolean',
        ];
    }

    // RelaciÃ³n con empresa
    public function empresa()
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    // RelaciÃ³n con empleado
    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'empleado_id');
    }

    // Relación con usuario que desbloqueó
    public function desbloqueadoPor()
    {
        return $this->belongsTo(Usuario::class, 'desbloqueada_por');
    }

    // RelaciÃ³n con cotizaciones
    public function cotizaciones()
    {
        return $this->hasMany(Cotizacione::class, 'usuario_creador_id');
    }

    // RelaciÃ³n con autorizaciones de cancelaciÃ³n como solicitante
    public function autorizacionesCancelacionSolicitante()
    {
        return $this->hasMany(AutorizacionesCancelacione::class, 'usuario_solicitante_id');
    }

    // RelaciÃ³n con autorizaciones de cancelaciÃ³n como resolutor
    public function autorizacionesCancelacionResolutor()
    {
        return $this->hasMany(AutorizacionesCancelacione::class, 'usuario_resolutor_id');
    }

    // RelaciÃ³n con notificaciones
    public function notificaciones()
    {
        return $this->hasMany(Notificacione::class, 'usuario_id');
    }

    // RelaciÃ³n con clientes
    public function clientes()
    {
        return $this->hasMany(Cliente::class, 'usuario_id');
    }

    public function hasRole($role): bool
    {
        return $this->rol === $role;
    }

    public function isSuperAdmin(): bool
    {
        return $this->rol === 'superadmin';
    }

    /** Envía la recuperación de contraseña por correo y también por WhatsApp si está configurado. */
    public function sendPasswordResetNotification($token): void
    {
        try {
            $this->notify(new ResetPassword($token));
        } catch (\Throwable $e) {
            Log::error('Error al enviar correo de recuperación de contraseña', [
                'usuario_id' => $this->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $this->getEmailForPasswordReset(),
            ], false));

            app(WhatsAppService::class)->enviarAUsuario(
                $this,
                "SIGESGA - Recuperación de contraseña:\n"
                . "Solicitaste restablecer tu contraseña. Abre este enlace para crear una nueva:\n{$url}\n\n"
                . "Si no solicitaste este cambio, ignora este mensaje."
            );
        } catch (\Throwable $e) {
            Log::error('Error al enviar recuperación de contraseña por WhatsApp', [
                'usuario_id' => $this->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function isAdmin(): bool
    {
        return $this->rol === 'admin';
    }

    public function isAdminOrSuperAdmin(): bool
    {
        return in_array($this->rol, ['superadmin', 'admin'], true);
    }

    public function isCotizador(): bool
    {
        return $this->rol === 'cotizador';
    }

    public function isOperador(): bool
    {
        return $this->rol === 'operador';
    }

    public function isCliente(): bool
    {
        return $this->rol === 'cliente';
    }
}
