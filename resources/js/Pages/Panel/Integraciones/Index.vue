<script setup>
import { computed, ref } from 'vue'
import { router, useForm, usePage } from '@inertiajs/vue3'
import AppLayout from '@/Pages/Panel/AppLayout.vue'
import NeumorphicButton from '@/Components/NeumorphicButton.vue'
import Badge from '@/Components/Badge.vue'

const page = usePage()
const integraciones = computed(() => page.props.integraciones || [])
const editando = ref(null)

const form = useForm({
  activo: true,
  api_key: '',
  // Mercado Pago
  modo: 'pruebas',
  webhook_secret: '',
  // Gmail
  correo: '',
  nombre_remitente: '',
  // WhatsApp
  telefono: '',
  phone_number_id: '',
  waba_id: '',
  template_name: '',
})

const pruebaWhatsAppForm = useForm({
  telefono_prueba: '',
})

const iconos = {
  card: 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
  whatsapp: 'M21 11.5a8.38 8.38 0 01-.9 3.8 8.5 8.5 0 01-7.6 4.7 8.38 8.38 0 01-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 01-.9-3.8 8.5 8.5 0 014.7-7.6 8.38 8.38 0 013.8-.9h.5a8.48 8.48 0 018 8v.5z',
  mail: 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
}

function iconPath(item) {
  return iconos[item.icono] || 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4'
}

function resumenItem(item) {
  const c = item.config || {}
  if (item.proveedor === 'mercadopago') {
    if (c.ambiente_valido === false) return 'El Access Token debe comenzar con APP_USR- y el entorno debe ser Pruebas o Producción.'
    if (!item.configurado) return 'Aún sin Access Token guardado.'
    const modo = `Modo: ${c.modo === 'produccion' ? 'Producción (cobros reales)' : 'Pruebas (Sandbox)'}`
    if (!c.webhook_https) return `${modo}. Falta HTTPS para recibir webhooks.`
    if (!c.webhook_secret_configurada) return `${modo}. Falta configurar la firma del webhook.`
    return `${modo}. Webhook listo.`
  }
  if (item.proveedor === 'gmail') {
    return c.correo ? `Remitente: ${c.nombre_remitente || 'SIGESGA'} (${c.correo})` : 'Aún sin correo configurado.'
  }
  if (item.proveedor === 'whatsapp') {
    return c.telefono ? `Número: ${c.telefono}` : 'Aún sin número configurado.'
  }
  return ''
}

function toggleActivo(id, current) {
  router.put(route('panel.integraciones.update', { id }), { activo: !current }, { preserveScroll: true })
}

function abrirConfig(item) {
  editando.value = item
  const c = item.config || {}
  form.clearErrors()
  form.activo = Boolean(item.activo)
  form.api_key = ''
  form.modo = c.modo || 'pruebas'
  form.webhook_secret = ''
  form.correo = c.correo || ''
  form.nombre_remitente = c.nombre_remitente || ''
  form.telefono = c.telefono || ''
  form.phone_number_id = c.phone_number_id || ''
  form.waba_id = c.waba_id || ''
  form.template_name = c.template_name || ''
  pruebaWhatsAppForm.clearErrors()
  pruebaWhatsAppForm.telefono_prueba = c.telefono || ''
}

function probarWhatsApp() {
  pruebaWhatsAppForm.post(route('panel.integraciones.whatsapp.probar'), {
    preserveScroll: true,
  })
}

function guardarConfig() {
  if (!editando.value) return

  const proveedor = editando.value.proveedor
  let payload = { activo: form.activo }
  if (form.api_key) payload.api_key = form.api_key

  if (proveedor === 'mercadopago') {
    payload = { ...payload, modo: form.modo }
    if (form.webhook_secret) payload.webhook_secret = form.webhook_secret
  } else if (proveedor === 'gmail') {
    payload = {
      ...payload,
      correo: form.correo,
      nombre_remitente: form.nombre_remitente,
    }
  } else if (proveedor === 'whatsapp') {
    payload = {
      ...payload,
      telefono: form.telefono,
      phone_number_id: form.phone_number_id,
      waba_id: form.waba_id,
      template_name: form.template_name,
    }
  }

  form.transform(() => payload).put(route('panel.integraciones.update', { id: editando.value.id }), {
    preserveScroll: true,
    onSuccess: () => {
      editando.value = null
      form.reset()
    },
  })
}
</script>

<template>
  <!-- Panel exclusivo de Super Administrador para configurar integraciones externas -->
  <AppLayout>
    <div class="space-y-6">
      <div>
        <h1 class="text-2xl font-bold text-gray-800">Integraciones y Credenciales</h1>
        <p class="text-sm text-gray-500 mt-1">
          Configura aquí tu pasarela de pagos, correo de envío y WhatsApp. Las llaves fijas de Google Maps y Postalia se mantienen en el servidor.
        </p>
      </div>

      <div class="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3">
        <div
          v-for="item in integraciones"
          :key="item.id"
          class="rounded-3xl bg-[var(--color-surface)] p-6 shadow-[8px_8px_16px_var(--neumorphic-dark),-8px_-8px_16px_var(--neumorphic-light)] space-y-4"
        >
          <div class="flex items-center gap-4">
            <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-[var(--color-bg)] shadow-[4px_4px_8px_var(--neumorphic-dark),-4px_-4px_8px_var(--neumorphic-light)]">
              <svg class="h-7 w-7 text-[var(--color-primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" :d="iconPath(item)" /></svg>
            </div>
            <div>
              <h3 class="text-lg font-semibold text-gray-800">{{ item.titulo }}</h3>
              <Badge :variant="item.configurado ? 'success' : 'neutral'">{{ item.configurado ? 'Configurado' : 'Sin configurar' }}</Badge>
            </div>
          </div>

          <p class="min-h-[2.5rem] text-sm text-gray-500">{{ item.descripcion || 'Integración con servicio externo.' }}</p>
          <p class="text-xs text-gray-600 font-medium">{{ resumenItem(item) }}</p>

          <div class="flex items-center justify-between">
            <span class="text-sm text-gray-600">Estado activo</span>
            <button
              type="button"
              @click="toggleActivo(item.id, item.activo)"
              class="relative h-7 w-12 rounded-full transition-colors duration-200"
              :class="item.activo ? 'bg-[var(--color-primary)]' : 'bg-gray-300'"
            >
              <span
                class="absolute left-0.5 top-0.5 h-6 w-6 rounded-full bg-white shadow transition-transform duration-200"
                :class="item.activo ? 'translate-x-5' : 'translate-x-0'"
              ></span>
            </button>
          </div>

          <NeumorphicButton type="button" variant="secondary" class="w-full" @click="abrirConfig(item)">
            Configurar
          </NeumorphicButton>
        </div>
      </div>

      <!-- Modal de configuración amigable por proveedor -->
      <div v-if="editando" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="editando = null">
        <div class="bg-[#EEF2F7] rounded-3xl p-6 w-full max-w-lg max-h-[90vh] overflow-y-auto shadow-2xl space-y-4">
          <h2 class="text-lg font-bold text-gray-800">Configurar {{ editando.titulo }}</h2>

          <!-- Campos Mercado Pago -->
          <template v-if="editando.proveedor === 'mercadopago'">
            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Entorno de cobro</label>
              <select
                v-model="form.modo"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              >
                <option value="pruebas">Pruebas (Sandbox — sin dinero real)</option>
                <option value="produccion">Producción (cobros reales)</option>
              </select>
              <p v-if="form.errors.modo" class="text-xs text-red-500 mt-1">{{ form.errors.modo }}</p>
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Token privado (Access Token)</label>
              <input
                v-model="form.api_key"
                type="password"
                :placeholder="editando.configurado ? 'Dejar vacío para conservar el token actual' : 'Pega aquí tu Access Token privado'"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
              <p class="text-[11px] text-gray-500 mt-1">Checkout Pro usa el Access Token APP_USR- de la aplicación. Selecciona Pruebas o Producción según el panel del que copiaste el token; se guarda cifrado y no se vuelve a mostrar.</p>
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Secreto del webhook</label>
              <input
                v-model="form.webhook_secret"
                type="password"
                :placeholder="editando.config.webhook_secret_configurada ? 'Dejar vacío para conservar el secreto actual' : 'Pega aquí la clave generada por Mercado Pago'"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
              <p v-if="form.errors.webhook_secret" class="text-xs text-red-500 mt-1">{{ form.errors.webhook_secret }}</p>
              <p class="text-[11px] text-gray-500 mt-1">En Mercado Pago: Tu aplicación → Webhooks → Configurar notificación. Revela y copia la clave generada. Se guarda cifrada.</p>
            </div>

            <div class="rounded-2xl border border-indigo-100 bg-white/60 p-3.5 text-xs text-gray-600 space-y-2">
              <p class="font-semibold text-gray-800">URL de notificaciones</p>
              <template v-if="editando.config.webhook_url">
                <code class="block break-all rounded-lg bg-gray-100 p-2 text-[10px] text-indigo-700">{{ editando.config.webhook_url }}</code>
                <template v-if="editando.config.webhook_tiene_intento">
                  <p>Esta es la URL real del último intento. Úsala para simular una notificación Payments desde el panel de Mercado Pago.</p>
                </template>
                <template v-else>
                  <p>Esta URL es una plantilla: no configures REFERENCIA literalmente. Crea primero un intento de pago para obtener una URL real.</p>
                </template>
                <p>SIGESGA envía automáticamente la URL real de cada intento al crear la preferencia. Activa el evento Payments. En pruebas, el retorno automático también reconcilia el pago; si Mercado Pago no envía notificaciones, usa la simulación con la URL real.</p>
              </template>
              <p v-else class="text-amber-700">APP_URL debe usar HTTPS para que Mercado Pago acepte el webhook. En producción configura https://www.sigesga.com.</p>
            </div>
          </template>

          <!-- Campos Gmail / Correo -->
          <template v-else-if="editando.proveedor === 'gmail'">
            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Correo electrónico de envío</label>
              <input
                v-model="form.correo"
                type="email"
                placeholder="gruas.sigesga@gmail.com"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
              <p v-if="form.errors.correo" class="text-xs text-red-500 mt-1">{{ form.errors.correo }}</p>
              <p class="text-[11px] text-gray-500 mt-1">Cuenta de Gmail desde la cual saldrán cotizaciones, facturas y avisos.</p>
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Nombre que verán tus clientes</label>
              <input
                v-model="form.nombre_remitente"
                type="text"
                placeholder="Ej. Grúas SIGESGA"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Contraseña de aplicación de Google</label>
              <input
                v-model="form.api_key"
                type="password"
                :placeholder="editando.configurado ? 'Dejar vacío para conservar la contraseña actual' : 'Clave de 16 letras de Google'"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
              <p class="text-[11px] text-gray-500 mt-1">No es tu contraseña normal de Gmail; se genera en Cuenta de Google → Seguridad → Contraseñas de aplicaciones.</p>
            </div>
          </template>

          <!-- Campos WhatsApp -->
          <template v-else-if="editando.proveedor === 'whatsapp'">
            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Número de WhatsApp (con lada)</label>
              <input
                v-model="form.telefono"
                type="text"
                placeholder="Ej. 525512345678"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">ID del número de teléfono (Phone Number ID)</label>
              <input
                v-model="form.phone_number_id"
                type="text"
                placeholder="Ej. 1412221008643552"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Identificador de la cuenta de WhatsApp Business (WABA ID)</label>
              <input
                v-model="form.waba_id"
                type="text"
                placeholder="Ej. 1607800507139057 (opcional)"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Plantilla aprobada en Meta (opcional)</label>
              <input
                v-model="form.template_name"
                type="text"
                placeholder="Ej. aviso_servicio_sigesga"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
              <p class="text-[11px] text-gray-500 mt-1">Si escribes el nombre de tu plantilla de Utilidad aprobada (con 2 variables: nombre y mensaje), los avisos llegarán a cualquier número sin depender de la ventana de 24 h.</p>
            </div>

            <div>
              <label class="block text-xs font-semibold text-gray-600 uppercase mb-1">Token de acceso de WhatsApp</label>
              <input
                v-model="form.api_key"
                type="password"
                :placeholder="editando.configurado ? 'Dejar vacío para conservar el token actual' : 'Pega aquí tu token permanente de Meta'"
                class="w-full bg-[#E8EDF2] text-gray-800 rounded-2xl px-4 py-2.5 text-sm shadow-[inset_4px_4px_8px_#d0d5da,inset_-4px_-4px_8px_#ffffff] focus:outline-none focus:ring-2 focus:ring-indigo-300"
              />
              <p class="text-[11px] text-gray-500 mt-1">Se guarda cifrado y nunca se vuelve a mostrar.</p>
            </div>

            <div v-if="editando.configurado && editando.activo" class="rounded-2xl border border-emerald-200 bg-white/70 p-3.5 space-y-2">
              <p class="text-xs font-semibold text-gray-800">Probar envío de WhatsApp</p>
              <div class="flex gap-2">
                <input
                  v-model="pruebaWhatsAppForm.telefono_prueba"
                  type="text"
                  placeholder="Número destino (ej. 525512345678)"
                  class="flex-1 bg-[#E8EDF2] text-gray-800 rounded-xl px-3 py-2 text-xs shadow-[inset_3px_3px_6px_#d0d5da,inset_-3px_-3px_6px_#ffffff] focus:outline-none"
                />
                <NeumorphicButton type="button" variant="secondary" :loading="pruebaWhatsAppForm.processing" @click="probarWhatsApp">
                  Probar
                </NeumorphicButton>
              </div>
              <p v-if="pruebaWhatsAppForm.errors.telefono_prueba" class="text-xs text-red-500">{{ pruebaWhatsAppForm.errors.telefono_prueba }}</p>
            </div>
          </template>

          <label class="flex items-center gap-2 text-sm text-gray-700 pt-1">
            <input type="checkbox" v-model="form.activo" class="rounded border-gray-300 text-indigo-600" />
            Activar esta integración
          </label>

          <div class="flex gap-3 pt-2">
            <NeumorphicButton type="button" :loading="form.processing" @click="guardarConfig" class="flex-1">Guardar cambios</NeumorphicButton>
            <NeumorphicButton type="button" variant="secondary" @click="editando = null">Cancelar</NeumorphicButton>
          </div>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
