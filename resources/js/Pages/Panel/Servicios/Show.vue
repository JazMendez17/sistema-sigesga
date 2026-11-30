<script setup>
import { ref, computed } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import AppLayout from '@/Pages/Panel/AppLayout.vue'
import Badge from '@/Components/Badge.vue'
import NeumorphicButton from '@/Components/NeumorphicButton.vue'
import NeumorphicInput from '@/Components/NeumorphicInput.vue'
import { showValidationErrors } from '@/Stores/notification'

const props = defineProps({ servicio: Object })
const page = usePage()
const esOperador = computed(() => page.props.auth?.user?.rol === 'operador')
const puedeOperar = computed(() => ['superadmin', 'admin', 'cotizador', 'operador'].includes(page.props.auth?.user?.rol))
const rutaRegreso = computed(() => page.props.auth?.user?.rol === 'cliente' ? 'panel.cliente.cotizaciones' : 'panel.servicios.index')

const RADIO_GPS_PRECISO_METROS = 100
const RADIO_WIFI_LAPTOP_METROS = 650
const verificandoGps = ref(false)
const alertaDistancia = ref('')
const mostrarModal = ref(false)
const mostrarModalCancelacion = ref(false)
const form = useForm({
  estado: '',
  kms_termino_servicio: '',
  observaciones: '',
  operador_lat: null,
  operador_lng: null,
  operador_accuracy: null,
})

const formCancelacion = useForm({
  motivo_cancelacion: '',
  tipo_incidencia: 'otro',
})

function calcularDistanciaMetros(lat1, lng1, lat2, lng2) {
  const R = 6371000
  const toRad = (g) => (g * Math.PI) / 180
  const dLat = toRad(lat2 - lat1)
  const dLng = toRad(lng2 - lng1)
  const a =
    Math.sin(dLat / 2) * Math.sin(dLat / 2) +
    Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng / 2) * Math.sin(dLng / 2)
  return 2 * R * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a))
}

function obtenerPosicionOperador() {
  return new Promise((resolve, reject) => {
    // 1. Si estamos en la APK nativa de Android, usar LocationManager nativo (instantáneo en interiores y exteriores)
    if (typeof window !== 'undefined' && typeof window.SigesgaNative?.obtenerUbicacion === 'function') {
      try {
        const raw = window.SigesgaNative.obtenerUbicacion()
        if (raw) {
          const parsed = JSON.parse(raw)
          if (typeof parsed?.lat === 'number' && typeof parsed?.lng === 'number') {
            resolve({
              lat: parsed.lat,
              lng: parsed.lng,
              accuracy: Number(parsed.accuracy || 0),
            })
            return
          }
        }
      } catch {
        // continuar al fallback de geolocation del navegador
      }
    }

    if (!navigator.geolocation) {
      reject(new Error('Tu dispositivo no soporta geolocalización GPS.'))
      return
    }

    const resolverPos = (pos) => resolve({
      lat: pos.coords.latitude,
      lng: pos.coords.longitude,
      accuracy: Number(pos.coords.accuracy || 0),
    })

    // 2. Primer intento: alta precisión con caché reciente de 15s
    navigator.geolocation.getCurrentPosition(
      resolverPos,
      (err) => {
        if (err?.code === 1) {
          reject(new Error('Permiso de GPS denegado. Activa tu ubicación para confirmar tu llegada.'))
          return
        }
        // 3. Reintento automático con red/Wi-Fi (para interiores donde el satélite tarda)
        navigator.geolocation.getCurrentPosition(
          resolverPos,
          () => reject(new Error('No se pudo obtener tu ubicación GPS. Verifica que el GPS del teléfono esté encendido e intenta de nuevo.')),
          { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 }
        )
      },
      { enableHighAccuracy: true, timeout: 8000, maximumAge: 15000 }
    )
  })
}

async function validarCercaniaOperador(estadoObjetivo) {
  alertaDistancia.value = ''
  const requiereGps = esOperador.value && ['en_sitio_origen', 'en_destino', 'finalizado'].includes(estadoObjetivo)
  if (!requiereGps) {
    return { ok: true, coords: null }
  }

  verificandoGps.value = true
  try {
    const coords = await obtenerPosicionOperador()
    const esOrigen = estadoObjetivo === 'en_sitio_origen'
    const targetLat = esOrigen ? props.servicio?.origen_lat : props.servicio?.destino_lat
    const targetLng = esOrigen ? props.servicio?.origen_lng : props.servicio?.destino_lng

    if (targetLat !== null && targetLat !== undefined && targetLng !== null && targetLng !== undefined) {
      const dist = calcularDistanciaMetros(coords.lat, coords.lng, Number(targetLat), Number(targetLng))
      const accuracy = Math.max(coords.accuracy || 0, 0)
      // Celular con GPS real (accuracy <= 30m): radio 100m; laptop/Wi-Fi o baja precisión (>30m): radio 650m
      const radioPermitido = accuracy > 30 ? Math.max(RADIO_WIFI_LAPTOP_METROS, Math.min(accuracy, 1000)) : RADIO_GPS_PRECISO_METROS

      if (dist > radioPermitido) {
        const distTexto = dist >= 1000 ? `${(dist / 1000).toFixed(2)} km` : `${dist.toFixed(1)} m`
        const accTexto = accuracy > 0 ? ` · precisión ±${Math.round(accuracy)} m` : ''
        const msg = esOrigen
          ? `Acércate al origen, estás demasiado lejos (${distTexto}${accTexto}).`
          : `Acércate al destino, estás demasiado lejos (${distTexto}${accTexto}).`
        alertaDistancia.value = msg
        showValidationErrors([msg])
        return { ok: false, coords }
      }
    }

    return { ok: true, coords }
  } catch (err) {
    const msg = err?.message || 'No se pudo verificar tu ubicación GPS.'
    alertaDistancia.value = msg
    showValidationErrors([msg])
    return { ok: false, coords: null }
  } finally {
    verificandoGps.value = false
  }
}

async function finalizar() {
  const { ok, coords } = await validarCercaniaOperador('finalizado')
  if (!ok) return
  form.estado = 'finalizado'
  form.operador_lat = coords?.lat ?? null
  form.operador_lng = coords?.lng ?? null
  form.operador_accuracy = coords?.accuracy ?? null
  form.post(route('panel.servicios.avanzar', { id: props.servicio.id }), {
    onSuccess: () => { mostrarModal.value = false },
  })
}

function enviarCancelacion() {
  formCancelacion.post(route('panel.servicios.solicitar-cancelacion', { id: props.servicio.id }), { onSuccess: () => mostrarModalCancelacion.value = false })
}

const esActivo = computed(() => ['asignado','inicio_servicio','en_sitio_origen','salida_destino','en_destino'].includes(props.servicio?.estatus))

async function avanzar(estado) {
  if (estado === 'finalizado') {
    const { ok, coords } = await validarCercaniaOperador('finalizado')
    if (!ok) return
    form.operador_lat = coords?.lat ?? null
    form.operador_lng = coords?.lng ?? null
    form.operador_accuracy = coords?.accuracy ?? null
    mostrarModal.value = true
    return
  }

  const { ok, coords } = await validarCercaniaOperador(estado)
  if (!ok) return

  router.post(route('panel.servicios.avanzar', { id: props.servicio.id }), {
    estado,
    operador_lat: coords?.lat ?? null,
    operador_lng: coords?.lng ?? null,
    operador_accuracy: coords?.accuracy ?? null,
  })
}

function formatKm(valor) {
  return valor === null || valor === undefined || valor === '' ? '' : Number(valor).toLocaleString('es-MX') + ' km'
}

const pasos = [
  { key: 'asignado', label: 'Asignado', icon: '📋' },
  { key: 'inicio_servicio', label: 'En Camino', icon: '🚀' },
  { key: 'en_sitio_origen', label: 'En Origen', icon: '📍' },
  { key: 'salida_destino', label: 'En Tránsito', icon: '🚚' },
  { key: 'en_destino', label: 'En Destino', icon: '🏁' },
  { key: 'finalizado', label: 'Finalizado', icon: '✅' },
]

const idxActual = computed(() => pasos.findIndex(p => p.key === props.servicio?.estatus))
const finalizado = computed(() => ['finalizado','cancelado'].includes(props.servicio?.estatus))
const pasoActual = computed(() => pasos.find(p => p.key === props.servicio?.estatus))

const botonFlujo = {
  asignado: { label: 'Iniciar Servicio', next: 'inicio_servicio' },
  inicio_servicio: { label: 'Llegué al Origen', next: 'en_sitio_origen' },
  en_sitio_origen: { label: 'Salir al Destino', next: 'salida_destino' },
  salida_destino: { label: 'Llegué al Destino', next: 'en_destino' },
  en_destino: { label: 'Finalizar Servicio', next: 'finalizado' },
}
</script>

<template>
  <AppLayout>
    <div class="space-y-6">
      <div class="flex items-center justify-between">
        <div><h1 class="text-2xl font-bold text-gray-800">{{ servicio?.folio || '—' }}</h1><p class="text-sm text-gray-500 mt-1">Detalle del servicio</p></div>
        <NeumorphicButton @click="router.visit(route(rutaRegreso))">Volver</NeumorphicButton>
      </div>
        <Badge :variant="finalizado && servicio?.estatus!=='cancelado' ? 'success' : servicio?.estatus==='cancelado' ? 'danger' : 'warning'">{{ $etiqueta(servicio?.estatus) }}</Badge>
      <!-- Stepped Progress Bar -->
      <div class="rounded-3xl bg-[#EEF2F7] p-4 sm:p-6 shadow-[8px_8px_16px_#d0d5da,-8px_-8px_16px_#ffffff] overflow-x-auto">
        <div class="flex items-center justify-between min-w-[460px]">
          <template v-for="(p, i) in pasos" :key="p.key">
            <div class="flex flex-col items-center gap-1 flex-1">
              <div class="w-10 h-10 rounded-full flex items-center justify-center text-lg transition-all duration-300"
                :class="i < idxActual ? 'bg-green-500 text-white shadow-lg' : i === idxActual ? 'bg-[var(--color-primary)] text-white shadow-lg scale-110' : 'bg-gray-300 text-gray-500'">
                {{ p.icon }}
              </div>
              <span class="text-xs font-medium text-center" :class="i <= idxActual ? 'text-gray-800' : 'text-gray-400'">{{ p.label }}</span>
            </div>
            <div v-if="i < pasos.length - 1" class="h-1 flex-1 rounded-full mx-1 transition-all duration-300"
              :class="i < idxActual ? 'bg-green-500' : i === idxActual ? 'bg-[var(--color-primary)]' : 'bg-gray-300'" />
          </template>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="neumorphic-card p-6 lg:col-span-2 space-y-5">
          <div class="grid grid-cols-2 gap-4">
            <div><p class="text-xs text-gray-500 uppercase">Cliente</p><p class="text-gray-800 font-medium">{{ servicio?.cliente || '—' }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">Fecha</p><p class="text-gray-800 font-medium">{{ servicio?.fecha || '—' }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">Operador</p><p class="text-gray-800 font-medium">{{ servicio?.operador || '—' }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">Unidad</p><p class="text-gray-800 font-medium">{{ servicio?.unidad || '—' }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">Tipo</p><p class="text-gray-800 font-medium">{{ servicio?.tipo || '—' }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">Estatus</p><Badge :variant="finalizado && servicio?.estatus!=='cancelado' ? 'success' : servicio?.estatus==='cancelado' ? 'danger' : 'warning'">{{ $etiqueta(servicio?.estatus) }}</Badge></div>
            <div class="col-span-2"><p class="text-xs text-gray-500 uppercase">Origen</p><p class="text-gray-800 font-medium">{{ servicio?.origen || '—' }}</p></div>
            <div class="col-span-2"><p class="text-xs text-gray-500 uppercase">Destino</p><p class="text-gray-800 font-medium">{{ servicio?.destino || '—' }}</p></div>
            <div v-if="servicio?.ruta_peajes_etiqueta" class="col-span-2 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-white/70 px-3.5 py-2.5 border border-gray-200/70">
              <div>
                <p class="text-[11px] text-gray-500 uppercase font-semibold">Ruta configurada en cotización</p>
                <p class="text-sm font-bold text-gray-800">{{ servicio.ruta_peajes_etiqueta }}</p>
              </div>
              <a v-if="servicio?.maps_url" :href="servicio.maps_url" target="_blank" rel="noopener noreferrer"
                class="rounded-xl bg-[var(--color-primary)] px-3.5 py-1.5 text-xs font-semibold text-white shadow hover:opacity-90">
                📍 Abrir ruta exacta en Maps
              </a>
            </div>
            <div class="col-span-2"><p class="text-xs text-gray-500 uppercase">Observaciones</p><p class="text-gray-600">{{ servicio?.observaciones || '—' }}</p></div>
          </div>

          <!-- Botón de acción -->
          <div v-if="!finalizado && puedeOperar" class="border-t border-gray-200 pt-4 space-y-3">
            <div v-if="alertaDistancia" class="rounded-2xl border border-red-200 bg-red-50 p-3.5 text-xs font-semibold text-red-700 flex items-start gap-2.5">
              <span class="text-base leading-none">⚠️</span>
              <span>{{ alertaDistancia }}</span>
            </div>
            <div v-if="esOperador && esActivo && servicio?.estatus !== 'asignado'" class="flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-indigo-50/80 border border-indigo-100 px-3.5 py-2.5 text-xs text-indigo-800">
              <span>📍 Verificación GPS activa: se valida que te encuentres cerca del punto indicado por el cliente al marcar llegada o finalización.</span>
              <a v-if="servicio?.maps_url" :href="servicio.maps_url" target="_blank" rel="noopener noreferrer" class="font-bold underline hover:text-indigo-950 shrink-0">
                Abrir ruta en Maps
              </a>
            </div>
            <button @click="avanzar(botonFlujo[servicio?.estatus]?.next)"
              v-if="esActivo"
              :disabled="verificandoGps"
              class="w-full py-4 px-6 text-white font-bold text-lg rounded-2xl transition-all duration-200 shadow-lg hover:scale-[1.02] disabled:opacity-60"
              :style="{ backgroundColor: 'var(--color-primary)' }">
              {{ verificandoGps ? 'Verificando ubicación GPS...' : (botonFlujo[servicio?.estatus]?.label || 'Actualizar') }}
            </button>
            <button @click="mostrarModalCancelacion = true"
              v-if="esActivo"
              class="w-full py-3 px-6 text-red-600 font-semibold rounded-2xl bg-[#EEF2F7] shadow-[3px_3px_6px_#d0d5da,-3px_-3px_6px_#ffffff] transition-all duration-200 hover:text-red-700 border border-red-200">
              Solicitar Cancelación
            </button>
            <p v-if="servicio?.estatus === 'solicitud_cancelacion'" class="text-center text-amber-600 font-medium py-4">
              Cancelación pendiente de autorización
            </p>
          </div>
          <div v-else-if="finalizado" class="border-t border-gray-200 pt-4 text-center text-sm text-gray-500">
            Servicio completado
          </div>
        </div>

        <div class="space-y-4">
          <div class="neumorphic-card p-6">
            <h3 class="font-semibold text-gray-800 mb-3">Bitácora de Tiempos</h3>
            <div class="space-y-2 text-sm">
              <p class="text-gray-500">Salida: <span class="text-gray-800">{{ servicio?.bitacora?.salida || '—' }}</span></p>
              <p class="text-gray-500">Llegada cliente: <span class="text-gray-800">{{ servicio?.bitacora?.llegada || '—' }}</span></p>
              <p class="text-gray-500">Término: <span class="text-gray-800">{{ servicio?.bitacora?.termino || '—' }}</span></p>
              <p class="text-gray-500">Regreso: <span class="text-gray-800">{{ servicio?.bitacora?.regreso || '—' }}</span></p>
            </div>
          </div>
          <div class="neumorphic-card p-6">
            <h3 class="font-semibold text-gray-800 mb-3">Kilometraje</h3>
            <div class="space-y-2 text-sm">
              <p class="text-gray-500">Salida: <span class="text-gray-800">{{ formatKm(servicio?.kms_salida) || '—' }}</span></p>
              <p class="text-gray-500">Llegada: <span class="text-gray-800">{{ formatKm(servicio?.kms_llegada_cliente) || '—' }}</span></p>
              <p class="text-gray-500">Término: <span class="text-gray-800">{{ formatKm(servicio?.kms_termino_servicio) || '—' }}</span></p>
              <p class="text-gray-500">Regreso: <span class="text-gray-800">{{ formatKm(servicio?.kms_regreso_base) || '—' }}</span></p>
              <p class="text-gray-500">Cobrados: <span class="text-gray-800">{{ formatKm(servicio?.kms_cobrados_reales) || '—' }}</span></p>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal Finalizar -->
    <div v-if="mostrarModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40" @click.self="mostrarModal = false">
      <div class="bg-white rounded-3xl p-6 w-full max-w-md mx-4 shadow-2xl space-y-4">
        <h2 class="text-lg font-semibold text-gray-800">Finalizar Servicio</h2>
        <NeumorphicInput v-model="form.kms_termino_servicio" label="Kilometraje Final" type="number" placeholder="0" />
        <div>
          <label class="block text-sm font-medium text-gray-600 mb-1">Observaciones</label>
          <textarea v-model="form.observaciones" rows="3" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300 resize-none" placeholder="Detalles del servicio..."></textarea>
        </div>
        <div class="flex gap-3 pt-2">
          <NeumorphicButton @click="finalizar()" :loading="form.processing">Confirmar Finalización</NeumorphicButton>
          <NeumorphicButton variant="secondary" @click="mostrarModal = false">Cancelar</NeumorphicButton>
        </div>
      </div>
    </div>

    <!-- Modal Solicitar Cancelación -->
    <div v-if="mostrarModalCancelacion" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40" @click.self="mostrarModalCancelacion = false">
      <div class="bg-white rounded-3xl p-6 w-full max-w-md mx-4 shadow-2xl space-y-4">
        <h2 class="text-lg font-semibold text-gray-800">Solicitar Cancelación</h2>
        <div>
          <label class="block text-sm font-medium text-gray-600 mb-1">Tipo de Incidencia</label>
          <select v-model="formCancelacion.tipo_incidencia" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300">
            <option value="cliente_cancela">El cliente cancela</option>
            <option value="operador_siniestro">Siniestro del operador</option>
            <option value="falla_mecanica">Falla mecánica</option>
            <option value="unidad_ponchada">Unidad ponchada</option>
            <option value="otro">Otro</option>
          </select>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-600 mb-1">Motivo</label>
          <textarea v-model="formCancelacion.motivo_cancelacion" rows="3" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300 resize-none" placeholder="Describe el motivo..."></textarea>
          <p v-if="formCancelacion.errors.motivo_cancelacion" class="mt-1 text-xs text-red-500">{{ formCancelacion.errors.motivo_cancelacion }}</p>
          <p v-if="formCancelacion.errors.tipo_incidencia" class="mt-1 text-xs text-red-500">{{ formCancelacion.errors.tipo_incidencia }}</p>
        </div>
        <div class="flex gap-3 pt-2">
          <NeumorphicButton variant="danger" @click="enviarCancelacion()" :loading="formCancelacion.processing">Enviar Solicitud</NeumorphicButton>
          <NeumorphicButton variant="secondary" @click="mostrarModalCancelacion = false">Cancelar</NeumorphicButton>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<style scoped>
.neumorphic-card { background: #EEF2F7; border-radius: 24px; box-shadow: 8px 8px 16px #d0d5da, -8px -8px 16px #ffffff; }
</style>
