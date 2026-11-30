<script setup>
import { computed, ref } from 'vue'
import { Head, useForm, usePage } from '@inertiajs/vue3'
import { useTheme } from '@/Composables/useTheme'
import { detectarDireccionActual } from '@/Composables/useUbicacionGps'
import CookieConsent from '@/Components/CookieConsent.vue'

useTheme()

const props = defineProps({
  tiposServicio: { type: Array, default: () => [] },
  empresaContacto: { type: Object, default: () => ({}) },
})

const page = usePage()
const flashSuccess = computed(() => page.props.flash?.success || '')
const authUser = computed(() => page.props.auth?.user || null)

const gpsEstado = ref({
  origen: { cargando: false, error: '', propuesta: null, confirmada: false },
  destino: { cargando: false, error: '', propuesta: null, confirmada: false },
})

const serviciosDisponibles = computed(() => {
  if (props.tiposServicio?.length) return props.tiposServicio
  return [
    'Grúa Plataforma',
    'Arrastre con Gancho',
    'Asistencia Vial',
    'Cambio de Llantas',
    'Paso de Corriente',
    'Cerrajería Automotriz',
  ]
})

const form = useForm({
  nombre: authUser.value?.name || '',
  telefono: authUser.value?.telefono || '',
  email: authUser.value?.email || '',
  tipo_servicio: '',
  urgencia: 'Emergencia inmediata',
  vehiculo_marca_modelo: '',
  vehiculo_anio_color: '',
  vehiculo_placas: '',
  condicion_vehiculo: 'Rueda libre (puede rodar)',
  aseguradora: '',
  ubicacion: '',
  destino: '',
  descripcion: '',
  acepta_terminos: false,
})

async function obtenerUbicacionActual(campo) {
  const estado = gpsEstado.value[campo]
  estado.error = ''
  estado.propuesta = null
  estado.cargando = true
  try {
    const data = await detectarDireccionActual()
    estado.propuesta = data
  } catch (err) {
    estado.error = err?.message || 'No se pudo obtener tu dirección.'
  } finally {
    estado.cargando = false
  }
}

function confirmarDireccionDetectada(campo) {
  const estado = gpsEstado.value[campo]
  if (!estado.propuesta?.direccion_completa) return
  if (campo === 'origen') {
    form.ubicacion = estado.propuesta.direccion_completa
  } else {
    form.destino = estado.propuesta.direccion_completa
  }
  estado.propuesta = null
  estado.confirmada = true
}

function descartarDireccionDetectada(campo) {
  gpsEstado.value[campo].propuesta = null
}

const submitForm = () => {
  form.post(route('solicitar.store'), {
    preserveScroll: true,
    onSuccess: () => {
      form.reset('tipo_servicio', 'vehiculo_marca_modelo', 'vehiculo_anio_color', 'vehiculo_placas', 'aseguradora', 'ubicacion', 'destino', 'descripcion', 'acepta_terminos')
      gpsEstado.value.origen.confirmada = false
      gpsEstado.value.destino.confirmada = false
    },
  })
}
</script>

<template>
  <Head title="Solicitar Servicio de Grúa - SIGESGA" />
  <CookieConsent />

  <div class="min-h-screen bg-[var(--color-bg,#E8EDF2)] py-8 px-4 sm:px-6 lg:px-8">
    <div class="mx-auto max-w-6xl space-y-6">
      <!-- Encabezado superior -->
      <div class="flex flex-wrap items-center justify-between gap-4 rounded-3xl bg-white/80 px-6 py-4 shadow-md border border-white/60">
        <div class="flex items-center gap-3">
          <div
            class="flex h-11 w-11 items-center justify-center rounded-2xl text-white font-bold text-lg shadow-md"
            :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }"
          >
            S
          </div>
          <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-400">Central de Asistencia Vial 24/7</p>
            <h1 class="text-xl font-bold text-gray-800">{{ empresaContacto?.nombre || 'SIGESGA' }} — Solicitud de Servicio</h1>
          </div>
        </div>
        <div class="flex items-center gap-3">
          <a
            href="/rastrear"
            class="rounded-xl border border-gray-200 bg-white px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50 transition"
          >
            Rastrear folio
          </a>
          <a
            :href="authUser ? '/panel/mis-cotizaciones' : '/'"
            class="rounded-xl bg-gray-100 px-4 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-200 transition"
          >
            {{ authUser ? '← Mi Panel' : '← Inicio' }}
          </a>
        </div>
      </div>

      <div v-if="flashSuccess" class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5 text-sm font-medium text-emerald-800 shadow-sm flex items-start gap-3">
        <svg class="h-5 w-5 shrink-0 text-emerald-600 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
        <div>
          <p class="font-bold">Solicitud registrada correctamente</p>
          <p class="mt-0.5 text-emerald-700">{{ flashSuccess }}</p>
        </div>
      </div>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <!-- Columna principal: Formulario real de solicitud -->
        <form @submit.prevent="submitForm" class="lg:col-span-2 space-y-6 rounded-3xl bg-white/90 p-6 sm:p-8 shadow-xl border border-white">
          <!-- 1. Datos de contacto -->
          <div class="space-y-4">
            <div class="flex items-center gap-2 border-b border-gray-100 pb-2">
              <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold text-white" :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }">1</span>
              <h2 class="text-base font-bold text-gray-800">Datos de Contacto</h2>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Nombre completo *</label>
                <input v-model="form.nombre" type="text" required placeholder="Ej. Carlos Méndez"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
                <p v-if="form.errors.nombre" class="mt-1 text-xs text-red-500">{{ form.errors.nombre }}</p>
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Teléfono / WhatsApp *</label>
                <input v-model="form.telefono" type="tel" required placeholder="10 dígitos (ej. 5512345678)"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
                <p v-if="form.errors.telefono" class="mt-1 text-xs text-red-500">{{ form.errors.telefono }}</p>
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Correo electrónico</label>
                <input v-model="form.email" type="email" placeholder="tu@correo.com"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
                <p v-if="form.errors.email" class="mt-1 text-xs text-red-500">{{ form.errors.email }}</p>
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Aseguradora (si aplica)</label>
                <input v-model="form.aseguradora" type="text" placeholder="Ej. GNP, Qualitas o dejar vacío si es particular"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
              </div>
            </div>
          </div>

          <!-- 2. Datos del vehículo -->
          <div class="space-y-4">
            <div class="flex items-center gap-2 border-b border-gray-100 pb-2">
              <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold text-white" :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }">2</span>
              <h2 class="text-base font-bold text-gray-800">Datos del Vehículo</h2>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Marca y modelo *</label>
                <input v-model="form.vehiculo_marca_modelo" type="text" required placeholder="Ej. Nissan Versa, Honda CR-V"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
                <p v-if="form.errors.vehiculo_marca_modelo" class="mt-1 text-xs text-red-500">{{ form.errors.vehiculo_marca_modelo }}</p>
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Año y color</label>
                <input v-model="form.vehiculo_anio_color" type="text" placeholder="Ej. 2021 Gris plata"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Placas</label>
                <input v-model="form.vehiculo_placas" type="text" placeholder="Ej. ABC-123-D"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm uppercase text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Condición del vehículo</label>
                <select v-model="form.condicion_vehiculo"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300">
                  <option>Rueda libre (puede rodar)</option>
                  <option>Llantas bloqueadas / transmisión trabada</option>
                  <option>Siniestrado / choque</option>
                  <option>En estacionamiento subterráneo o sótano</option>
                  <option>Solo requiere asistencia en sitio</option>
                </select>
              </div>
            </div>
          </div>

          <!-- 3. Servicio y ubicaciones -->
          <div class="space-y-4">
            <div class="flex items-center gap-2 border-b border-gray-100 pb-2">
              <span class="flex h-6 w-6 items-center justify-center rounded-full text-xs font-bold text-white" :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }">3</span>
              <h2 class="text-base font-bold text-gray-800">Servicio y Ubicación</h2>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Tipo de servicio *</label>
                <select v-model="form.tipo_servicio" required
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300">
                  <option value="">Selecciona un servicio...</option>
                  <option v-for="srv in serviciosDisponibles" :key="srv" :value="srv">{{ srv }}</option>
                </select>
                <p v-if="form.errors.tipo_servicio" class="mt-1 text-xs text-red-500">{{ form.errors.tipo_servicio }}</p>
              </div>
              <div>
                <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Urgencia</label>
                <select v-model="form.urgencia"
                  class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300">
                  <option>Emergencia inmediata</option>
                  <option>Programado para hoy</option>
                  <option>Solo cotización previa</option>
                </select>
              </div>
            </div>

            <div>
              <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                <label class="block text-xs font-semibold uppercase text-gray-500">Ubicación de origen *</label>
                <button type="button" @click="obtenerUbicacionActual('origen')" :disabled="gpsEstado.origen.cargando"
                  class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 disabled:opacity-50">
                  {{ gpsEstado.origen.cargando ? 'Buscando dirección...' : '📍 Usar mi ubicación actual' }}
                </button>
              </div>
              <input v-model="form.ubicacion" @input="gpsEstado.origen.confirmada = false" type="text" required placeholder="Ej. Venustiano Carranza 5, Col. Centro, Municipio, C.P."
                class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
              <div v-if="gpsEstado.origen.propuesta" class="mt-2 rounded-2xl border border-indigo-200 bg-indigo-50/90 p-3.5 text-xs space-y-2.5">
                <div class="flex items-start justify-between gap-2">
                  <div>
                    <p class="font-bold text-indigo-900">¿Es correcta esta dirección de origen?</p>
                    <p class="mt-0.5 text-indigo-800 font-medium">{{ gpsEstado.origen.propuesta.direccion_completa }}</p>
                  </div>
                  <a :href="`https://www.google.com/maps?q=${gpsEstado.origen.propuesta.lat},${gpsEstado.origen.propuesta.lng}`" target="_blank" rel="noopener noreferrer"
                    class="shrink-0 text-[11px] font-semibold text-indigo-600 underline hover:text-indigo-800">
                    Ver en mapa
                  </a>
                </div>
                <div class="flex flex-wrap gap-2">
                  <button type="button" @click="confirmarDireccionDetectada('origen')"
                    class="rounded-xl bg-indigo-600 px-3.5 py-1.5 font-semibold text-white hover:bg-indigo-700 transition">
                    ✓ Confirmar dirección
                  </button>
                  <button type="button" @click="descartarDireccionDetectada('origen')"
                    class="rounded-xl border border-gray-300 bg-white px-3 py-1.5 font-medium text-gray-600 hover:bg-gray-50 transition">
                    Cancelar y escribir manual
                  </button>
                </div>
              </div>
              <p v-if="gpsEstado.origen.confirmada" class="mt-1 text-xs font-medium text-emerald-700">✓ Dirección de origen confirmada. Puedes ajustar número exterior o referencias si hace falta.</p>
              <p v-if="gpsEstado.origen.error" class="mt-1 text-xs text-amber-600">{{ gpsEstado.origen.error }}</p>
              <p v-if="form.errors.ubicacion" class="mt-1 text-xs text-red-500">{{ form.errors.ubicacion }}</p>
            </div>

            <div>
              <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                <label class="block text-xs font-semibold uppercase text-gray-500">Dirección de destino (opcional)</label>
                <button type="button" @click="obtenerUbicacionActual('destino')" :disabled="gpsEstado.destino.cargando"
                  class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 disabled:opacity-50">
                  {{ gpsEstado.destino.cargando ? 'Buscando dirección...' : '📍 Usar mi ubicación actual' }}
                </button>
              </div>
              <input v-model="form.destino" @input="gpsEstado.destino.confirmada = false" type="text" placeholder="Ej. Venustiano Carranza 5, taller, agencia o domicilio de entrega"
                class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" />
              <div v-if="gpsEstado.destino.propuesta" class="mt-2 rounded-2xl border border-indigo-200 bg-indigo-50/90 p-3.5 text-xs space-y-2.5">
                <div class="flex items-start justify-between gap-2">
                  <div>
                    <p class="font-bold text-indigo-900">¿Es correcta esta dirección de destino?</p>
                    <p class="mt-0.5 text-indigo-800 font-medium">{{ gpsEstado.destino.propuesta.direccion_completa }}</p>
                  </div>
                  <a :href="`https://www.google.com/maps?q=${gpsEstado.destino.propuesta.lat},${gpsEstado.destino.propuesta.lng}`" target="_blank" rel="noopener noreferrer"
                    class="shrink-0 text-[11px] font-semibold text-indigo-600 underline hover:text-indigo-800">
                    Ver en mapa
                  </a>
                </div>
                <div class="flex flex-wrap gap-2">
                  <button type="button" @click="confirmarDireccionDetectada('destino')"
                    class="rounded-xl bg-indigo-600 px-3.5 py-1.5 font-semibold text-white hover:bg-indigo-700 transition">
                    ✓ Confirmar dirección
                  </button>
                  <button type="button" @click="descartarDireccionDetectada('destino')"
                    class="rounded-xl border border-gray-300 bg-white px-3 py-1.5 font-medium text-gray-600 hover:bg-gray-50 transition">
                    Cancelar y escribir manual
                  </button>
                </div>
              </div>
              <p v-if="gpsEstado.destino.confirmada" class="mt-1 text-xs font-medium text-emerald-700">✓ Dirección de destino confirmada. Puedes ajustar detalles si hace falta.</p>
              <p v-if="gpsEstado.destino.error" class="mt-1 text-xs text-amber-600">{{ gpsEstado.destino.error }}</p>
            </div>

            <div>
              <label class="block text-xs font-semibold uppercase text-gray-500 mb-1.5">Observaciones adicionales</label>
              <textarea v-model="form.descripcion" rows="3" placeholder="Detalles útiles para el operador (altura de acceso, falla presentada, horario preferido...)"
                class="w-full rounded-2xl bg-[#EEF2F7] px-4 py-3 text-sm text-gray-800 shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300 resize-none"></textarea>
            </div>
          </div>

          <!-- Aceptación de términos -->
          <div class="rounded-2xl border border-gray-200 bg-gray-50/80 p-4 space-y-1">
            <label class="flex items-start gap-3 cursor-pointer text-xs text-gray-600">
              <input v-model="form.acepta_terminos" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
              <span>
                Acepto el <strong>Aviso de Privacidad y Términos de Servicio</strong>, y autorizo que <strong>{{ empresaContacto?.nombre || 'SIGESGA' }}</strong> me contacte por teléfono, correo o WhatsApp para dar seguimiento y cotizar mi solicitud.
              </span>
            </label>
            <p v-if="form.errors.acepta_terminos" class="text-xs text-red-500 pl-7">{{ form.errors.acepta_terminos }}</p>
          </div>

          <button type="submit" :disabled="form.processing"
            class="w-full rounded-2xl py-3.5 text-sm font-bold text-white shadow-lg transition hover:opacity-95 disabled:opacity-50"
            :style="{ backgroundColor: 'var(--color-primary, #4F46E5)' }">
            {{ form.processing ? 'Enviando solicitud...' : 'Enviar Solicitud de Servicio' }}
          </button>
        </form>

        <!-- Columna lateral: Resumen y cómo funciona -->
        <div class="space-y-5">
          <div class="rounded-3xl bg-white/90 p-6 shadow-lg border border-white space-y-4">
            <h3 class="text-base font-bold text-gray-800">Resumen de tu Solicitud</h3>
            <div class="space-y-2.5 text-sm">
              <div class="flex justify-between gap-2"><span class="text-gray-500">Servicio:</span><strong class="text-gray-800 text-right">{{ form.tipo_servicio || 'Por seleccionar' }}</strong></div>
              <div class="flex justify-between gap-2"><span class="text-gray-500">Urgencia:</span><span class="font-medium text-amber-700 text-right">{{ form.urgencia }}</span></div>
              <div class="flex justify-between gap-2"><span class="text-gray-500">Vehículo:</span><span class="font-medium text-gray-800 text-right">{{ form.vehiculo_marca_modelo || '—' }}</span></div>
              <div class="flex justify-between gap-2"><span class="text-gray-500">Cobertura:</span><span class="font-medium text-gray-800 text-right">{{ form.aseguradora || 'Particular' }}</span></div>
            </div>
            <div v-if="form.ubicacion" class="rounded-2xl bg-[#EEF2F7] p-3 text-xs text-gray-700">
              <p class="font-semibold text-gray-500 uppercase mb-0.5">Origen</p>
              <p>{{ form.ubicacion }}</p>
            </div>
            <div v-if="form.destino" class="rounded-2xl bg-[#EEF2F7] p-3 text-xs text-gray-700">
              <p class="font-semibold text-gray-500 uppercase mb-0.5">Destino</p>
              <p>{{ form.destino }}</p>
            </div>
          </div>

          <div class="rounded-3xl p-6 text-white shadow-lg space-y-4" style="background: linear-gradient(135deg, var(--color-primary, #4F46E5), var(--color-secondary, #7C3AED));">
            <h3 class="text-base font-bold">¿Cómo funciona?</h3>
            <ol class="space-y-3 text-xs leading-relaxed opacity-95">
              <li class="flex gap-2.5"><span class="font-bold">1.</span><span>Envías los datos de tu vehículo y ubicación exacta.</span></li>
              <li class="flex gap-2.5"><span class="font-bold">2.</span><span>Nuestro equipo de cotización recibe el aviso al instante y te envía el presupuesto por correo y WhatsApp.</span></li>
              <li class="flex gap-2.5"><span class="font-bold">3.</span><span>Al aprobar, asignamos operador y unidad con seguimiento en tiempo real mediante folio.</span></li>
            </ol>
            <div v-if="empresaContacto?.telefono || empresaContacto?.email" class="border-t border-white/20 pt-3 text-xs space-y-1">
              <p class="font-semibold uppercase opacity-80">Atención directa</p>
              <p v-if="empresaContacto?.telefono">Tel: {{ empresaContacto.telefono }}</p>
              <p v-if="empresaContacto?.email">{{ empresaContacto.email }}</p>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
