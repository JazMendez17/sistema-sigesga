<script setup>
import { ref, onMounted } from 'vue'

const COOKIE_NAME = 'sigesga_cookie_consent'
const visible = ref(false)
const mostrarConfig = ref(false)
const preferenciasAceptadas = ref(true)
const analiticaAceptada = ref(false)
const modoSoloEsenciales = ref(false)

function leerCookie(nombre) {
  if (typeof document === 'undefined') return null
  const prefix = `${nombre}=`
  const encontrada = document.cookie
    .split(';')
    .map((c) => c.trim())
    .find((c) => c.startsWith(prefix))
  return encontrada ? decodeURIComponent(encontrada.slice(prefix.length)) : null
}

function guardarConsentimiento(nivel, preferencias, analitica) {
  const payload = JSON.stringify({
    version: 2,
    level: nivel,
    essential: true,
    preferences: Boolean(preferencias),
    analytics: Boolean(analitica),
    accepted_at: new Date().toISOString(),
  })

  try {
    localStorage.setItem(COOKIE_NAME, payload)
  } catch {
    // ignorar si localStorage está restringido
  }

  const secureFlag = typeof window !== 'undefined' && window.location.protocol === 'https:' ? '; Secure' : ''
  document.cookie = `${COOKIE_NAME}=${encodeURIComponent(nivel)}; Max-Age=${60 * 60 * 24 * 180}; Path=/; SameSite=Lax${secureFlag}`

  visible.value = false
  mostrarConfig.value = false
  modoSoloEsenciales.value = false
}

function aceptarTodas() {
  preferenciasAceptadas.value = true
  analiticaAceptada.value = true
  guardarConsentimiento('all', true, true)
}

function abrirConfigurar() {
  modoSoloEsenciales.value = false
  mostrarConfig.value = !mostrarConfig.value
}

function seleccionarSoloEsenciales() {
  preferenciasAceptadas.value = false
  analiticaAceptada.value = false
  modoSoloEsenciales.value = true
  mostrarConfig.value = true
}

function guardarPreferencias() {
  const nivel = (preferenciasAceptadas.value || analiticaAceptada.value) ? 'custom' : 'essential'
  guardarConsentimiento(nivel, preferenciasAceptadas.value, analiticaAceptada.value)
}

onMounted(() => {
  // Nunca mostrar el aviso de cookies dentro de la app móvil (SIGESGA.apk)
  if (typeof window !== 'undefined' && (/SIGESGA-APK/i.test(navigator.userAgent || '') || typeof window.SigesgaNative !== 'undefined')) {
    visible.value = false
    return
  }

  let guardado = leerCookie(COOKIE_NAME)
  if (!guardado) {
    try {
      guardado = localStorage.getItem(COOKIE_NAME)
    } catch {
      guardado = null
    }
  }
  if (!guardado) {
    visible.value = true
  }
})
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition-all duration-300 ease-out"
      enter-from-class="opacity-0 translate-y-6"
      enter-to-class="opacity-100 translate-y-0"
      leave-active-class="transition-all duration-200 ease-in"
      leave-from-class="opacity-100 translate-y-0"
      leave-to-class="opacity-0 translate-y-6"
    >
      <div
        v-if="visible"
        role="dialog"
        aria-live="polite"
        aria-label="Aviso de cookies, términos y privacidad"
        class="fixed bottom-4 left-4 right-4 z-[9990] mx-auto max-w-4xl max-h-[85vh] overflow-y-auto rounded-3xl border border-gray-200/80 bg-white/95 p-5 shadow-2xl backdrop-blur-md sm:p-6"
      >
        <div class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
          <div class="space-y-1.5 text-sm text-gray-700">
            <div class="flex items-center gap-2">
              <span
                class="inline-flex h-7 w-7 items-center justify-center rounded-xl text-white text-xs font-bold"
                :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }"
              >
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                </svg>
              </span>
              <h2 class="font-bold text-gray-900">Términos, Cookies y Protección de Datos</h2>
            </div>
            <p class="leading-relaxed text-gray-600">
              Utilizamos cookies técnicas y cifradas esenciales para mantener tu sesión segura, prevenir ataques CSRF y resguardar tus datos personales, cotizaciones y pólizas. Puedes revisar y elegir tus preferencias antes de continuar.
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-2 sm:flex-nowrap md:shrink-0">
            <button
              type="button"
              @click="abrirConfigurar"
              class="rounded-2xl border border-gray-300 bg-white px-4 py-2.5 text-xs font-semibold text-gray-700 transition hover:bg-gray-50"
            >
              {{ mostrarConfig && !modoSoloEsenciales ? 'Ocultar opciones' : 'Configurar' }}
            </button>
            <button
              type="button"
              @click="seleccionarSoloEsenciales"
              class="rounded-2xl border px-4 py-2.5 text-xs font-semibold transition"
              :class="modoSoloEsenciales ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-transparent bg-gray-100 text-gray-800 hover:bg-gray-200'"
            >
              Solo esenciales
            </button>
            <button
              type="button"
              @click="aceptarTodas"
              class="rounded-2xl px-5 py-2.5 text-xs font-semibold text-white shadow-md transition hover:opacity-95"
              :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }"
            >
              Aceptar todo
            </button>
          </div>
        </div>

        <div v-if="mostrarConfig" class="mt-4 space-y-3 border-t border-gray-200 pt-4 text-xs text-gray-600">
          <div v-if="modoSoloEsenciales" class="rounded-2xl border border-indigo-200 bg-indigo-50/80 px-4 py-2.5 text-indigo-800">
            <strong>Modo «Solo esenciales» seleccionado:</strong> se desactivaron las cookies opcionales y solo permanecerán activas las estrictamente necesarias para seguridad e inicio de sesión. Puedes revisar el detalle abajo y confirmar.
          </div>

          <div class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-2xl border border-green-100 bg-gray-50 p-3.5">
              <div class="flex items-center justify-between gap-2">
                <span class="font-semibold text-gray-800">Esenciales de seguridad</span>
                <span class="rounded-full bg-green-100 px-2.5 py-0.5 text-[10px] font-semibold text-green-700">Siempre activas</span>
              </div>
              <p class="mt-1.5 leading-relaxed">
                Sesión cifrada (<code>HttpOnly</code>, <code>SameSite=Lax</code>) y protección <code>XSRF-TOKEN</code> obligatorias para operar el sistema y proteger tu cuenta.
              </p>
            </div>

            <div class="rounded-2xl border border-gray-200/80 bg-gray-50 p-3.5">
              <label class="flex cursor-pointer items-center justify-between gap-2">
                <span class="font-semibold text-gray-800">Preferencias de interfaz</span>
                <input
                  v-model="preferenciasAceptadas"
                  type="checkbox"
                  @change="modoSoloEsenciales = false"
                  class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                />
              </label>
              <p class="mt-1.5 leading-relaxed">
                Recuerdan tus ajustes locales de visualización, tema y filtros dentro del portal sin compartir datos con terceros.
              </p>
            </div>

            <div class="rounded-2xl border border-gray-200/80 bg-gray-50 p-3.5">
              <label class="flex cursor-pointer items-center justify-between gap-2">
                <span class="font-semibold text-gray-800">Mejora de servicio</span>
                <input
                  v-model="analiticaAceptada"
                  type="checkbox"
                  @change="modoSoloEsenciales = false"
                  class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                />
              </label>
              <p class="mt-1.5 leading-relaxed">
                Permite medir tiempos de carga y estabilidad del sitio para mejorar la atención de solicitudes de grúa.
              </p>
            </div>
          </div>

          <div class="rounded-2xl bg-gray-50/80 p-3 text-[11px] leading-relaxed text-gray-500">
            <strong class="text-gray-700">Términos y privacidad:</strong> Tus datos de contacto, ubicación y vehículo se utilizan únicamente para cotizar, coordinar tu servicio de grúa, emitir comprobantes/facturas y enviarte notificaciones operativas por correo o WhatsApp.
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
            <p class="text-[11px] text-gray-500">
              Datos aislados por empresa, contraseñas cifradas y pagos procesados de forma segura con Mercado Pago.
            </p>
            <button
              type="button"
              @click="guardarPreferencias"
              class="rounded-xl px-4 py-2 text-xs font-semibold text-white shadow-sm transition hover:opacity-95"
              :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }"
            >
              {{ modoSoloEsenciales ? 'Confirmar solo esenciales' : 'Guardar mis preferencias' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
