import axios from 'axios'

/**
 * Obtiene la ubicación GPS del navegador y la convierte en una dirección legible
 * (calle, número, colonia, municipio, estado, CP) mediante el backend.
 * Nunca devuelve coordenadas crudas como dirección.
 */
export function detectarDireccionActual() {
  return new Promise((resolve, reject) => {
    const consultarDireccion = async (lat, lng) => {
      try {
        const { data } = await axios.get('/api/ubicacion/reverse-geocode', {
          params: { lat, lng },
        })

        if (!data?.direccion_completa) {
          reject(new Error('No se encontró una dirección legible para tu ubicación. Escríbela manualmente.'))
          return
        }

        resolve(data)
      } catch (err) {
        const msg = err?.response?.data?.message || 'No se pudo obtener el nombre de la calle para tu ubicación. Escríbela manualmente.'
        reject(new Error(msg))
      }
    }

    // 1. Usar ubicación nativa Android si estamos en SIGESGA.apk
    if (typeof window !== 'undefined' && typeof window.SigesgaNative?.obtenerUbicacion === 'function') {
      try {
        const raw = window.SigesgaNative.obtenerUbicacion()
        if (raw) {
          const parsed = JSON.parse(raw)
          if (typeof parsed?.lat === 'number' && typeof parsed?.lng === 'number') {
            consultarDireccion(parsed.lat, parsed.lng)
            return
          }
        }
      } catch {
        // continuar al fallback estándar
      }
    }

    if (!navigator.geolocation) {
      reject(new Error('Tu navegador no permite geolocalización automática.'))
      return
    }

    navigator.geolocation.getCurrentPosition(
      (pos) => consultarDireccion(pos.coords.latitude, pos.coords.longitude),
      (geoErr) => {
        if (geoErr?.code === 1) {
          reject(new Error('Permiso de ubicación denegado. Actívalo en tu navegador o escribe la dirección manualmente.'))
          return
        }
        navigator.geolocation.getCurrentPosition(
          (pos) => consultarDireccion(pos.coords.latitude, pos.coords.longitude),
          () => reject(new Error('No se pudo obtener tu ubicación actual. Verifica que el GPS esté encendido o escríbela manualmente.')),
          { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 }
        )
      },
      { enableHighAccuracy: true, timeout: 8000, maximumAge: 30000 }
    )
  })
}
