<script setup>
import { ref, computed, watch } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppLayout from '@/Pages/Panel/AppLayout.vue'
import NeumorphicInput from '@/Components/NeumorphicInput.vue'
import NeumorphicButton from '@/Components/NeumorphicButton.vue'
import CotizacionRutas from '@/Components/CotizacionRutas.vue'
import { useFormValidation } from '@/Composables/useFormValidation'
import { detectarDireccionActual } from '@/Composables/useUbicacionGps'
import { showValidationErrors } from '@/Stores/notification'

const page = usePage()
const cotizacion = computed(() => page.props.cotizacion ?? null)
const isEdit = computed(() => Boolean(cotizacion.value))
const esCliente = computed(() => Boolean(page.props.esCliente))
const clienteActual = computed(() => page.props.clienteActual ?? null)
const clientes = computed(() => page.props.clientes ?? [])
const tiposServicio = computed(() => page.props.tiposServicio ?? [])
const submitted = ref(false)
const cargandoTarifa = ref(false)
const tarifaAplicada = ref(null)
// Estado para autocompletado de código postal
const coloniasOrigen = ref([])
const coloniasDestino = ref([])
const cargandoColoniasOrigen = ref(false)
const cargandoColoniasDestino = ref(false)
const errorColoniasOrigen = ref('')
const errorColoniasDestino = ref('')
const consultasCP = { origen: 0, destino: 0 }

const casetasPeaje = ref(Number(page.props.cotizacion?.costo_aprox_casetas ?? 0) || 0)
const monedaCasetas = ref('MXN')

const gpsCotizacion = ref({
  origen: { cargando: false, error: '', propuesta: null, confirmada: false },
  destino: { cargando: false, error: '', propuesta: null, confirmada: false },
})

async function detectarGpsCotizacion(tipo) {
  const estado = gpsCotizacion.value[tipo]
  estado.error = ''
  estado.propuesta = null
  estado.cargando = true
  try {
    estado.propuesta = await detectarDireccionActual()
  } catch (err) {
    estado.error = err?.message || 'No se pudo detectar tu dirección actual.'
  } finally {
    estado.cargando = false
  }
}

async function confirmarGpsCotizacion(tipo) {
  const estado = gpsCotizacion.value[tipo]
  const data = estado.propuesta
  if (!data) return

  const dir = form[tipo]
  dir.calle = data.calle || data.direccion_completa || ''
  dir.numero_exterior = data.numero_exterior || ''
  dir.codigo_postal = data.codigo_postal || ''
  dir.pais = data.pais || 'México'

  if (tipo === 'origen') {
    form.origen_lat = data.lat ?? null
    form.origen_lng = data.lng ?? null
  } else {
    form.destino_lat = data.lat ?? null
    form.destino_lng = data.lng ?? null
  }

  if (dir.codigo_postal && /^\d{5}$/.test(dir.codigo_postal)) {
    await buscarColoniasPorCP(dir.codigo_postal, tipo)
  }

  const coloniasRef = tipo === 'origen' ? coloniasOrigen : coloniasDestino
  if (data.colonia) {
    const match = coloniasRef.value.find(
      (c) => c.toLowerCase() === data.colonia.toLowerCase()
    )
    if (match) {
      dir.colonia = match
    } else {
      if (!coloniasRef.value.includes(data.colonia)) {
        coloniasRef.value = [data.colonia, ...coloniasRef.value]
      }
      dir.colonia = data.colonia
    }
  }
  if (!dir.estado && data.estado) dir.estado = data.estado
  if (!dir.municipio_alcaldia && data.municipio_alcaldia) dir.municipio_alcaldia = data.municipio_alcaldia

  estado.propuesta = null
  estado.confirmada = true
}

function descartarGpsCotizacion(tipo) {
  gpsCotizacion.value[tipo].propuesta = null
}

function direccionParaRuta(direccion) {
  return [
    direccion.calle,
    direccion.numero_exterior,
    direccion.colonia,
    direccion.municipio_alcaldia,
    direccion.estado,
    direccion.codigo_postal ? `CP ${direccion.codigo_postal}` : '',
    'México',
  ].filter(Boolean).join(', ')
}

function direccionEsValida(direccion) {
  return Boolean(direccion.calle?.trim() && direccion.municipio_alcaldia?.trim() && direccion.estado?.trim() && /^\d{5}$/.test(direccion.codigo_postal || ''))
}

// Aplica la ruta seleccionada en el mapa al formulario de cotización:
// distancia (alimenta el cálculo por km) y coordenadas (se guardan en la cotización).
function aplicarRuta(r) {
  form.distancia_km = r.distancia_km
  form.origen_lat = r.origen_lat ?? form.origen_lat ?? null
  form.origen_lng = r.origen_lng ?? form.origen_lng ?? null
  form.destino_lat = r.destino_lat ?? form.destino_lat ?? null
  form.destino_lng = r.destino_lng ?? form.destino_lng ?? null
  form.ruta_polyline = r.polyline ?? null
  form.tiempo_estimado_minutos = r.duracion_segundos ? Math.max(1, Math.round(r.duracion_segundos / 60)) : null
  casetasPeaje.value = r.costo_peaje || 0
  monedaCasetas.value = r.moneda_peaje || 'MXN'
  calcularTotal()
}

function formatearCasetas() {
  return new Intl.NumberFormat('es-MX', { style: 'currency', currency: monedaCasetas.value }).format(casetasPeaje.value)
}

// Autocompletado de código postal usando Postalia API (proxy interno)
async function buscarColoniasPorCP(cp, tipo) {
  const cpLimpio = cp.trim()
  const direccion = form[tipo]
  const colonias = tipo === 'origen' ? coloniasOrigen : coloniasDestino
  const cargando = tipo === 'origen' ? cargandoColoniasOrigen : cargandoColoniasDestino
  const error = tipo === 'origen' ? errorColoniasOrigen : errorColoniasDestino
  const consulta = ++consultasCP[tipo]

  if (!cpLimpio || cpLimpio.length !== 5 || !/^\d{5}$/.test(cpLimpio)) {
    direccion.estado = ''
    direccion.municipio_alcaldia = ''
    direccion.colonia = ''
    colonias.value = []
    error.value = ''
    return
  }

  cargando.value = true
  error.value = ''
  colonias.value = []
  direccion.colonia = ''

  try {
    const { data } = await axios.get(route('panel.api.codigo-postal.buscar', { cp: cpLimpio }))
    if (consulta !== consultasCP[tipo]) return
    direccion.estado = data.estado || ''
    direccion.municipio_alcaldia = data.municipio || ''
    colonias.value = Array.isArray(data.colonias) ? data.colonias : []
    if (!direccion.estado || !direccion.municipio_alcaldia || !colonias.value.length) {
      error.value = 'El código postal no tiene colonias disponibles.'
    }
  } catch (e) {
    console.error('Error al buscar colonias:', e)
    if (consulta !== consultasCP[tipo]) return
    direccion.estado = ''
    direccion.municipio_alcaldia = ''
    direccion.colonia = ''
    colonias.value = []
    error.value = e?.response?.data?.message || 'No se pudo consultar el código postal.'
  } finally {
    if (consulta === consultasCP[tipo]) cargando.value = false
  }
}

// Llamar al autocompletado cuando se completa el CP (5 dígitos) o al perder foco
function handleCodigoPostalInput(cp, tipo) {
  const colonias = tipo === 'origen' ? coloniasOrigen : coloniasDestino
  const cpLimpio = cp.trim()
  if (cpLimpio.length === 5 && /^\d{5}$/.test(cpLimpio)) {
    buscarColoniasPorCP(cpLimpio, tipo)
  } else {
    colonias.value = []
  }
}

function handleCodigoPostalBlur(cp, tipo) {
  const colonias = tipo === 'origen' ? coloniasOrigen : coloniasDestino
  const cpLimpio = cp.trim()
  if (cpLimpio.length === 5 && /^\d{5}$/.test(cpLimpio) && !colonias.value.length) {
    buscarColoniasPorCP(cpLimpio, tipo)
  }
}

const cotInicial = page.props.cotizacion ?? null

const form = useForm({
  cliente_id: cotInicial?.cliente_id ?? page.props.clienteActual?.id ?? '',
  tipo_servicio_id: cotInicial?.tipo_servicio_id ?? '',
  origen: { calle: cotInicial?.origen_direccion ?? '', numero_exterior:'', numero_interior:'', colonia:'', codigo_postal:'', municipio_alcaldia:'', estado:'', pais:'México', referencias:'' },
  destino: { calle: cotInicial?.destino_direccion ?? '', numero_exterior:'', numero_interior:'', colonia:'', codigo_postal:'', municipio_alcaldia:'', estado:'', pais:'México', referencias:'' },
  origen_lat: cotInicial?.origen_lat ?? null,
  origen_lng: cotInicial?.origen_lng ?? null,
  destino_lat: cotInicial?.destino_lat ?? null,
  destino_lng: cotInicial?.destino_lng ?? null,
  ruta_polyline: cotInicial?.ruta_polyline ?? null,
  tiempo_estimado_minutos: cotInicial?.tiempo_estimado_minutos ?? null,
  distancia_km: cotInicial?.distancia_km ?? '',
  costo_total: cotInicial?.costo_total ?? '',
  costo_banderazo: cotInicial?.costo_banderazo ?? '',
  km_incluidos: cotInicial?.km_incluidos ?? '',
  costo_km_extra: cotInicial?.costo_km ?? '',
  cubre_casetas: Boolean(cotInicial?.incluye_peajes ?? false),
  descuento_pct: cotInicial?.descuento_pct ?? '',
  convenio_id: cotInicial?.convenio_aplicado_id ?? '',
  tarifa_empresa_aplicada_id: cotInicial?.tarifa_empresa_aplicada_id ?? '',
  observaciones: cotInicial?.observaciones ?? '',
})

// Auto-llenado al cambiar cliente o tipo de servicio
watch([() => form.cliente_id, () => form.tipo_servicio_id], async ([clienteId, servicioId]) => {
  if (!clienteId || !servicioId) return
  cargandoTarifa.value = true
  tarifaAplicada.value = null
  try {
    const { data } = await axios.get('/panel/api/cotizacion/tarifa', { params: { cliente_id: clienteId, tipo_servicio_id: servicioId } })
    if (data) {
      tarifaAplicada.value = data
      form.costo_banderazo = data.banderazo || ''
      form.km_incluidos = data.km_incluidos || ''
      form.costo_km_extra = data.costo_km_extra || ''
      form.cubre_casetas = Boolean(data.incluye_casetas ?? data.cubre_casetas)
      form.descuento_pct = data.descuento_pct || ''
      form.convenio_id = data.convenio_id || ''
      form.tarifa_empresa_aplicada_id = data.tarifa_empresa_id || ''
      calcularTotal()
    }
  } catch (e) {
    console.error('Error al obtener tarifa:', e)
  } finally {
    cargandoTarifa.value = false
  }
})

function calculosDetalle() {
  const banderazo = parseFloat(form.costo_banderazo) || 0
  const km = parseFloat(form.distancia_km) || 0
  const kmIncluidos = parseFloat(form.km_incluidos) || 0
  const kmExcedentes = Math.max(0, km - kmIncluidos)
  const costoKm = parseFloat(form.costo_km_extra) || 0
  const costoKmTotal = kmExcedentes * costoKm
  const descuentoPct = Math.min(100, Math.max(0, parseFloat(form.descuento_pct) || 0))
  const subtotalBruto = banderazo + costoKmTotal
  const montoDescuento = subtotalBruto * (descuentoPct / 100)
  const subtotalNeto = Math.max(banderazo, subtotalBruto - montoDescuento)
  const iva = subtotalNeto * 0.16
  // Casetas: si la empresa las cubre (cubre_casetas) no se cargan al cliente.
  const casetas = form.cubre_casetas ? 0 : casetasPeaje.value
  return {
    banderazo, kmExcedentes, costoKm, costoKmTotal,
    descuentoPct, montoDescuento, subtotalBruto,
    subtotalNeto, iva, casetas, total: subtotalNeto + iva + casetas
  }
}

function calcularTotal() {
  form.costo_total = calculosDetalle().total.toFixed(2)
}

watch(
  [
    () => form.distancia_km,
    () => form.costo_banderazo,
    () => form.km_incluidos,
    () => form.costo_km_extra,
    () => form.descuento_pct,
    () => form.cubre_casetas,
  ],
  () => calcularTotal()
)

const rules = {
  cliente_id: ['required'],
  tipo_servicio_id: ['required'],
}
const val = useFormValidation(form, rules)
const mostrandoPreview = ref(false)

function vistaPrevia() {
  submitted.value = true
  if (!val.validate()) { const e = Object.values(val.clientErrors.value).filter(Boolean); if (e.length) showValidationErrors(e); return }
  if (!form.origen.calle) { showValidationErrors(['La dirección de origen es obligatoria.']); return }
  if (esCliente.value && !(parseFloat(form.distancia_km) > 0)) { showValidationErrors(['Calcula y selecciona una ruta en el mapa antes de continuar.']); return }
  mostrandoPreview.value = true
}

function doSubmit() {
  if (!mostrandoPreview.value) { vistaPrevia(); return }
  const build = d => {
    const partes = [d.calle, d.numero_exterior, d.numero_interior, d.colonia, d.codigo_postal, d.municipio_alcaldia, d.estado]
      .filter(Boolean)
    if (partes.length > 1 && d.pais) partes.push(d.pais)
    return partes.join(', ') + (d.referencias ? ' (' + d.referencias + ')' : '')
  }
  const transformado = form.transform(data => {
    const calc = calculosDetalle()
    return {
      ...data,
      origen_direccion: build(data.origen),
      destino_direccion: build(data.destino),
      convenio_aplicado_id: data.convenio_id || null,
      tarifa_empresa_aplicada_id: data.tarifa_empresa_aplicada_id || null,
      km_excedente: calc.kmExcedentes,
      subtotal: calc.subtotalBruto,
      monto_descuento: calc.montoDescuento,
      descuento_pct: calc.descuentoPct,
      monto_iva: calc.iva,
      km_incluidos: parseFloat(data.km_incluidos) || 0,
      costo_aprox_casetas: casetasPeaje.value || 0,
      incluye_peajes: Boolean(data.cubre_casetas),
      costo_km: data.costo_km_extra,
      costo_total: calc.total,
    }
  })

  const opciones = {
    onSuccess: () => { if (!isEdit.value) form.reset(); mostrandoPreview.value = false },
    onError: (errors) => {
      const mensajes = Object.values(errors).flat().filter(Boolean)
      showValidationErrors(mensajes.length ? mensajes : ['No se pudo guardar la cotización. Revisa los datos e intenta de nuevo.'])
    },
  }

  if (isEdit.value) {
    transformado.put(route('panel.cotizaciones.update', cotizacion.value.id), opciones)
  } else if (esCliente.value) {
    transformado.post(route('panel.cotizaciones.store.cliente'), opciones)
  } else {
    transformado.post(route('panel.cotizaciones.store'), opciones)
  }
}

function clienteNombre() {
  const c = clientes.value.find(c => c.id == form.cliente_id)
  return c ? [c.nombre, c.apellido_paterno, c.apellido_materno].filter(Boolean).join(' ') : '—'
}

function servicioNombre() {
  const ts = tiposServicio.value.find(t => t.id == form.tipo_servicio_id)
  return ts?.nombre || '—'
}
function aseguradoraNombre() {
  if (tarifaAplicada.value?.origen === 'convenio') return tarifaAplicada.value.convenio_nombre || '—'
  return 'Particular (Tarifa Pública)'
}
</script>

<template>
  <AppLayout>
    <div class="space-y-6">
      <div>
        <h1 class="text-2xl font-bold text-gray-800">{{ isEdit ? 'Editar Cotización' : esCliente ? 'Solicitar Cotización' : 'Nueva Cotización' }}</h1>
        <p class="text-sm text-gray-500 mt-1">{{ isEdit ? 'Actualiza los datos de la cotización' : esCliente ? 'Selecciona origen, destino y ruta en el mapa para enviar tu cotización a revisión' : 'Llena los datos para generar una nueva cotización' }}</p>
      </div>
      <div class="neumorphic-card p-6 max-w-3xl">
        <form @submit.prevent="doSubmit" class="space-y-5">
          <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
            <div>
              <label class="block text-sm font-medium text-gray-600 mb-1">Cliente</label>
              <input
                v-if="esCliente"
                :value="clienteNombre()"
                readonly
                class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none"
              />
              <select v-else v-model="form.cliente_id" @change="val.handleInput('cliente_id')" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300">
                <option value="">Seleccionar cliente...</option>
                <option v-for="c in clientes" :key="c.id" :value="c.id">{{ c.nombre }} {{ c.apellido_paterno??'' }} {{ c.apellido_materno??'' }}</option>
              </select>
              <p v-if="val.getError('cliente_id')" class="text-sm text-red-500 mt-1">{{ val.getError('cliente_id') }}</p>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-600 mb-1">Tipo de Servicio</label>
              <select v-model="form.tipo_servicio_id" @change="val.handleInput('tipo_servicio_id')" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300">
                <option value="">Seleccionar tipo...</option>
                <option v-for="ts in tiposServicio" :key="ts.id" :value="ts.id">{{ ts.nombre }}</option>
              </select>
              <p v-if="val.getError('tipo_servicio_id')" class="text-sm text-red-500 mt-1">{{ val.getError('tipo_servicio_id') }}</p>
            </div>
          </div>

          <!-- Origen -->
          <div class="border-t border-gray-200 pt-4">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
              <p class="text-sm font-medium text-gray-600">Dirección de Origen</p>
              <button type="button" @click="detectarGpsCotizacion('origen')" :disabled="gpsCotizacion.origen.cargando"
                class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 disabled:opacity-50">
                {{ gpsCotizacion.origen.cargando ? 'Buscando dirección...' : '📍 Usar mi ubicación actual' }}
              </button>
            </div>
            <div v-if="gpsCotizacion.origen.propuesta" class="mb-4 rounded-2xl border border-indigo-200 bg-indigo-50/90 p-3.5 text-xs space-y-2.5">
              <div class="flex items-start justify-between gap-2">
                <div>
                  <p class="font-bold text-indigo-900">¿Es correcta esta dirección de origen?</p>
                  <p class="mt-0.5 text-indigo-800 font-medium">{{ gpsCotizacion.origen.propuesta.direccion_completa }}</p>
                </div>
                <a :href="`https://www.google.com/maps?q=${gpsCotizacion.origen.propuesta.lat},${gpsCotizacion.origen.propuesta.lng}`" target="_blank" rel="noopener noreferrer"
                  class="shrink-0 text-[11px] font-semibold text-indigo-600 underline hover:text-indigo-800">
                  Ver en mapa
                </a>
              </div>
              <div class="flex flex-wrap gap-2">
                <button type="button" @click="confirmarGpsCotizacion('origen')"
                  class="rounded-xl bg-indigo-600 px-3.5 py-1.5 font-semibold text-white hover:bg-indigo-700 transition">
                  ✓ Confirmar dirección
                </button>
                <button type="button" @click="descartarGpsCotizacion('origen')"
                  class="rounded-xl border border-gray-300 bg-white px-3 py-1.5 font-medium text-gray-600 hover:bg-gray-50 transition">
                  Cancelar
                </button>
              </div>
            </div>
            <p v-if="gpsCotizacion.origen.confirmada" class="mb-3 text-xs font-medium text-emerald-700">✓ Dirección de origen confirmada. Verifica calle, número y colonia si es necesario.</p>
            <p v-if="gpsCotizacion.origen.error" class="mb-3 text-xs text-amber-600">{{ gpsCotizacion.origen.error }}</p>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
               <NeumorphicInput v-model="form.origen.calle" label="Calle" placeholder="Av. Reforma" />
               <NeumorphicInput v-model="form.origen.numero_exterior" label="Núm. Exterior" placeholder="123" />
               <NeumorphicInput v-model="form.origen.numero_interior" label="Núm. Interior" placeholder="Opcional" />
               <div class="relative">
                 <label class="block text-sm font-medium text-gray-600 mb-2">Código Postal</label>
                 <div class="relative">
                   <input
                     v-model="form.origen.codigo_postal"
                     @input="handleCodigoPostalInput(form.origen.codigo_postal, 'origen')"
                     @blur="handleCodigoPostalBlur(form.origen.codigo_postal, 'origen')"
                     maxlength="5"
                     placeholder="06600"
                     class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 pr-12 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
                   />
                   <div v-if="cargandoColoniasOrigen" class="absolute right-3 top-9 text-indigo-500 text-sm">Buscando...</div>
                 </div>
               </div>
               <div>
                 <label class="block text-sm font-medium text-gray-600 mb-2">Colonia</label>
                 <select
                   v-model="form.origen.colonia"
                   :disabled="!coloniasOrigen.length || cargandoColoniasOrigen"
                   class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
                 >
                   <option value="">Seleccionar colonia...</option>
                   <option v-for="c in coloniasOrigen" :key="c" :value="c">{{ c }}</option>
                 </select>
                 <p v-if="cargandoColoniasOrigen" class="text-xs text-gray-400 mt-1">Buscando colonias...</p>
                 <p v-if="errorColoniasOrigen" class="text-xs text-orange-500 mt-1">{{ errorColoniasOrigen }}</p>
               </div>
               <div>
                 <label class="block text-sm font-medium text-gray-600 mb-2">Estado</label>
                 <input v-model="form.origen.estado" readonly placeholder="Se llenará con el CP" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none" />
               </div>
               <div>
                 <label class="block text-sm font-medium text-gray-600 mb-2">Municipio / Alcaldía</label>
                 <input v-model="form.origen.municipio_alcaldia" readonly placeholder="Se llenará con el CP" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none" />
              </div>
              <NeumorphicInput v-model="form.origen.pais" label="País" placeholder="México" />
              <div class="md:col-span-3"><NeumorphicInput v-model="form.origen.referencias" label="Referencias" placeholder="Entre calles X y Y" /></div>
            </div>
          </div>

<!-- Destino -->
           <div class="border-t border-gray-200 pt-4">
             <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
               <p class="text-sm font-medium text-gray-600">Dirección de Destino</p>
               <button type="button" @click="detectarGpsCotizacion('destino')" :disabled="gpsCotizacion.destino.cargando"
                 class="text-xs font-semibold text-indigo-600 hover:text-indigo-800 disabled:opacity-50">
                 {{ gpsCotizacion.destino.cargando ? 'Buscando dirección...' : '📍 Usar mi ubicación actual' }}
               </button>
             </div>
             <div v-if="gpsCotizacion.destino.propuesta" class="mb-4 rounded-2xl border border-indigo-200 bg-indigo-50/90 p-3.5 text-xs space-y-2.5">
               <div class="flex items-start justify-between gap-2">
                 <div>
                   <p class="font-bold text-indigo-900">¿Es correcta esta dirección de destino?</p>
                   <p class="mt-0.5 text-indigo-800 font-medium">{{ gpsCotizacion.destino.propuesta.direccion_completa }}</p>
                 </div>
                 <a :href="`https://www.google.com/maps?q=${gpsCotizacion.destino.propuesta.lat},${gpsCotizacion.destino.propuesta.lng}`" target="_blank" rel="noopener noreferrer"
                   class="shrink-0 text-[11px] font-semibold text-indigo-600 underline hover:text-indigo-800">
                   Ver en mapa
                 </a>
               </div>
               <div class="flex flex-wrap gap-2">
                 <button type="button" @click="confirmarGpsCotizacion('destino')"
                   class="rounded-xl bg-indigo-600 px-3.5 py-1.5 font-semibold text-white hover:bg-indigo-700 transition">
                   ✓ Confirmar dirección
                 </button>
                 <button type="button" @click="descartarGpsCotizacion('destino')"
                   class="rounded-xl border border-gray-300 bg-white px-3 py-1.5 font-medium text-gray-600 hover:bg-gray-50 transition">
                   Cancelar
                 </button>
               </div>
             </div>
             <p v-if="gpsCotizacion.destino.confirmada" class="mb-3 text-xs font-medium text-emerald-700">✓ Dirección de destino confirmada. Verifica calle, número y colonia si es necesario.</p>
             <p v-if="gpsCotizacion.destino.error" class="mb-3 text-xs text-amber-600">{{ gpsCotizacion.destino.error }}</p>
             <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
               <NeumorphicInput v-model="form.destino.calle" label="Calle" placeholder="Av. Reforma" />
               <NeumorphicInput v-model="form.destino.numero_exterior" label="Núm. Exterior" placeholder="123" />
               <NeumorphicInput v-model="form.destino.numero_interior" label="Núm. Interior" placeholder="Opcional" />
               <div class="relative">
                 <label class="block text-sm font-medium text-gray-600 mb-2">Código Postal</label>
                 <div class="relative">
                   <input
                     v-model="form.destino.codigo_postal"
                     @input="handleCodigoPostalInput(form.destino.codigo_postal, 'destino')"
                     @blur="handleCodigoPostalBlur(form.destino.codigo_postal, 'destino')"
                     maxlength="5"
                     placeholder="06600"
                     class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 pr-12 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
                   />
                   <div v-if="cargandoColoniasDestino" class="absolute right-3 top-9 text-indigo-500 text-sm">Buscando...</div>
                 </div>
               </div>
               <div>
                 <label class="block text-sm font-medium text-gray-600 mb-2">Colonia</label>
                 <select
                   v-model="form.destino.colonia"
                   :disabled="!coloniasDestino.length || cargandoColoniasDestino"
                   class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
                 >
                   <option value="">Seleccionar colonia...</option>
                   <option v-for="c in coloniasDestino" :key="c" :value="c">{{ c }}</option>
                 </select>
                 <p v-if="cargandoColoniasDestino" class="text-xs text-gray-400 mt-1">Buscando colonias...</p>
                 <p v-if="errorColoniasDestino" class="text-xs text-orange-500 mt-1">{{ errorColoniasDestino }}</p>
               </div>
               <div>
                 <label class="block text-sm font-medium text-gray-600 mb-2">Estado</label>
                 <input v-model="form.destino.estado" readonly placeholder="Se llenará con el CP" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none" />
               </div>
               <div>
                 <label class="block text-sm font-medium text-gray-600 mb-2">Municipio / Alcaldía</label>
                 <input v-model="form.destino.municipio_alcaldia" readonly placeholder="Se llenará con el CP" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none" />
               </div>
               <NeumorphicInput v-model="form.destino.pais" label="País" placeholder="México" />
               <div class="md:col-span-3"><NeumorphicInput v-model="form.destino.referencias" label="Referencias" placeholder="Entre calles X y Y" /></div>
             </div>
           </div>

          <!-- Cálculo de rutas y peajes (Google Maps) -->
          <div class="border-t border-gray-200 pt-4">
            <p class="text-sm font-medium text-gray-600 mb-3">Ruta y Peajes (Google Maps)</p>
            <p class="text-xs text-gray-400 mb-3">Selecciona origen y destino con el autocompletado, calcula las rutas y elige una opción. La distancia se aplica automáticamente a la cotización.</p>
            <CotizacionRutas
              :origen="direccionParaRuta(form.origen)"
              :destino="direccionParaRuta(form.destino)"
              :direcciones-validas="direccionEsValida(form.origen) && direccionEsValida(form.destino)"
              @seleccionada="aplicarRuta"
            />
            <p v-if="casetasPeaje > 0" class="mt-3 text-xs font-medium" :class="form.cubre_casetas ? 'text-gray-400' : 'text-orange-600'">
              Casetas estimadas de la ruta seleccionada: {{ formatearCasetas() }}
              <template v-if="form.cubre_casetas">(incluidas por la empresa — no se cargan al cliente)</template>
              <template v-else>(se suman al total de la cotización)</template>
            </p>
          </div>

          <!-- Info de tarifa aplicada -->
          <div v-if="tarifaAplicada" class="rounded-2xl bg-green-50 border border-green-200 p-4">
            <p class="text-sm text-green-700 font-medium">
              {{ tarifaAplicada.origen === 'convenio' ? 'Convenio: ' + tarifaAplicada.convenio_nombre : 'Tarifa Pública' }}
            </p>
            <p v-if="tarifaAplicada.origen !== 'convenio'" class="text-xs text-amber-700 mt-1">
              Cliente sin convenio con aseguradora: al aprobar la cotización se solicitarán los datos de su tarjeta para procesar el cobro.
            </p>
          </div>
          <div v-if="cargandoTarifa" class="text-sm text-gray-400">Cargando tarifa...</div>

          <div v-if="!esCliente" class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <NeumorphicInput v-model="form.costo_banderazo" label="Banderazo ($)" type="number" step="0.01" placeholder="Auto" />
            <NeumorphicInput v-model="form.km_incluidos" label="KM Incluidos" type="number" placeholder="Auto" />
            <NeumorphicInput v-model="form.costo_km_extra" label="Costo KM Extra ($)" type="number" step="0.01" placeholder="Auto" />
            <NeumorphicInput v-model="form.descuento_pct" label="Descuento (%)" type="number" step="0.01" placeholder="Auto" />
            <NeumorphicInput v-model="form.distancia_km" label="Distancia (km)" type="number" step="0.01" placeholder="0" />
            <NeumorphicInput v-model="form.costo_total" label="Costo Total Estimado ($)" type="number" step="0.01" placeholder="0.00" />
            <label class="flex items-center gap-2 cursor-pointer self-end pb-3">
              <input type="checkbox" v-model="form.cubre_casetas" class="w-5 h-5 rounded-md bg-[#E8EDF2] shadow-[inset_3px_3px_6px_#d0d5da,inset_-3px_-3px_6px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300 appearance-none checked:bg-[#4F46E5]" />
              <span class="text-sm font-medium text-gray-600">Cubre Casetas</span>
            </label>
          </div>
          <div v-else-if="form.distancia_km" class="rounded-2xl bg-white/80 border border-indigo-100 p-4 flex flex-wrap items-center justify-between gap-3 text-sm">
            <div>
              <p class="text-xs uppercase text-gray-500">Distancia seleccionada</p>
              <p class="font-semibold text-gray-800">{{ form.distancia_km }} km</p>
            </div>
            <div class="text-right">
              <p class="text-xs uppercase text-gray-500">Total estimado</p>
              <p class="text-lg font-bold text-[var(--color-primary,#4F46E5)]">${{ calculosDetalle().total.toFixed(2) }} MXN</p>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-600 mb-1">Observaciones</label>
            <textarea v-model="form.observaciones" class="w-full bg-[#E8EDF2] text-gray-700 rounded-2xl p-3 shadow-[inset_6px_6px_12px_#d0d5da,inset_-6px_-6px_12px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300" rows="3" placeholder="Notas adicionales..."></textarea>
          </div>
          <!-- Vista Previa -->
          <div v-if="mostrandoPreview" class="border-t border-gray-200 pt-4">
            <p class="text-sm font-medium text-gray-600 mb-3">Vista Previa de la Cotización</p>
            <div class="rounded-2xl bg-white border border-gray-200 p-6 space-y-2 text-sm shadow-sm">
              <div class="flex justify-between"><span class="text-gray-500">Cliente:</span><span class="font-medium">{{ clienteNombre() }}</span></div>
              <div class="flex justify-between"><span class="text-gray-500">Servicio:</span><span class="font-medium">{{ servicioNombre() }}</span></div>
              <div v-if="tarifaAplicada" class="flex justify-between"><span class="text-gray-500">{{ tarifaAplicada.origen === 'convenio' ? 'Convenio:' : 'Tarifa:' }}</span><span class="font-medium">{{ aseguradoraNombre() }}</span></div>
              <div><p class="text-xs text-gray-400 uppercase mb-1">Origen</p><p class="text-sm">{{ form.origen.calle }} {{ form.origen.numero_exterior }}, {{ form.origen.colonia }}, {{ form.origen.municipio_alcaldia }}, {{ form.origen.estado }}</p></div>
              <div><p class="text-xs text-gray-400 uppercase mb-1">Destino</p><p class="text-sm">{{ form.destino.calle }} {{ form.destino.numero_exterior }}, {{ form.destino.colonia }}, {{ form.destino.municipio_alcaldia }}, {{ form.destino.estado }}</p></div>
              <div class="border-t my-2"></div>
              <div class="flex justify-between"><span class="text-gray-500">Banderazo Base:</span><span class="font-medium">${{ calculosDetalle().banderazo.toFixed(2) }}</span></div>
              <div v-if="calculosDetalle().kmExcedentes > 0" class="flex justify-between"><span class="text-gray-500">Kilometraje Excedente ({{ calculosDetalle().kmExcedentes }} km × ${{ calculosDetalle().costoKm.toFixed(2) }}/km):</span><span class="font-medium text-orange-600">+${{ calculosDetalle().costoKmTotal.toFixed(2) }}</span></div>
              <div v-else class="flex justify-between"><span class="text-gray-500">Kilometraje ({{ form.distancia_km || '0' }} km dentro de {{ form.km_incluidos || '0' }} km incluidos):</span><span class="font-medium text-green-600">$0.00</span></div>
              <div class="flex justify-between font-semibold border-t pt-1"><span class="text-gray-700">Subtotal Bruto:</span><span>${{ calculosDetalle().subtotalBruto.toFixed(2) }}</span></div>
              <div v-if="calculosDetalle().descuentoPct > 0" class="flex justify-between"><span class="text-gray-500">Descuento ({{ calculosDetalle().descuentoPct }}%):</span><span class="font-medium text-red-600">-${{ calculosDetalle().montoDescuento.toFixed(2) }}</span></div>
              <div class="flex justify-between font-semibold"><span class="text-gray-700">Subtotal Neto:</span><span>${{ calculosDetalle().subtotalNeto.toFixed(2) }}</span></div>
              <div class="flex justify-between"><span class="text-gray-500">IVA (16%):</span><span class="font-medium">+${{ calculosDetalle().iva.toFixed(2) }}</span></div>
              <div v-if="calculosDetalle().casetas > 0" class="flex justify-between"><span class="text-gray-500">Peajes / Casetas ({{ formatearCasetas() }}):</span><span class="font-medium text-orange-600">+${{ calculosDetalle().casetas.toFixed(2) }}</span></div>
              <div class="border-t pt-2 flex justify-between font-bold text-base"><span class="text-gray-800">TOTAL FINAL:</span><span class="text-lg">${{ calculosDetalle().total.toFixed(2) }}</span></div>
              <div v-if="form.cubre_casetas" class="text-xs text-gray-400 mt-1">* Incluye cobertura de casetas/peaje</div>
              <div v-if="form.observaciones" class="border-t pt-2"><span class="text-gray-500 text-xs">Obs:</span> {{ form.observaciones }}</div>
            </div>
          </div>

          <div class="flex gap-3 pt-2">
            <template v-if="!mostrandoPreview">
              <NeumorphicButton @click="vistaPrevia" type="button">Vista Previa</NeumorphicButton>
            </template>
            <template v-else>
              <NeumorphicButton type="submit" :loading="form.processing">{{ esCliente ? 'Enviar a Revisión' : 'Confirmar y Guardar' }}</NeumorphicButton>
              <NeumorphicButton variant="secondary" @click="mostrandoPreview = false" type="button">Editar</NeumorphicButton>
            </template>
            <NeumorphicButton type="button" variant="secondary" @click="router.visit(esCliente ? route('panel.cliente.cotizaciones') : route('panel.cotizaciones.index'))">Cancelar</NeumorphicButton>
          </div>
        </form>
      </div>
    </div>
  </AppLayout>
</template>

<style scoped>
.neumorphic-card { background: #EEF2F7; border-radius: 24px; box-shadow: 8px 8px 16px #d0d5da, -8px -8px 16px #ffffff; }
</style>
