import axios from 'axios'

/**
 * Obtiene la ubicación GPS del navegador y la convierte en una dirección legible
 * (calle, número, colonia, municipio, estado, CP) mediante el backend.
 * Nunca devuelve coordenadas crudas como dirección.
 */
export function detectarDireccionActual() {
  return new Promise((resolve, reject) => {
    if (!navigator.geolocation) {
      reject(new Error('Tu navegador no permite geolocalización automática.'))
      return
    }

    navigator.geolocation.getCurrentPosition(
      async (pos) => {
        const lat = pos.coords.latitude
        const lng = pos.coords.longitude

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
      },
      (geoErr) => {
        if (geoErr?.code === 1) {
          reject(new Error('Permiso de ubicación denegado. Actívalo en tu navegador o escribe la dirección manualmente.'))
        } else if (geoErr?.code === 3) {
          reject(new Error('Se agotó el tiempo al obtener tu ubicación. Intenta de nuevo o escríbela manualmente.'))
        } else {
          reject(new Error('No se pudo obtener tu ubicación actual. Escríbela manualmente.'))
        }
      },
      { enableHighAccuracy: true, timeout: 12000, maximumAge: 30000 }
    )
  })
}
