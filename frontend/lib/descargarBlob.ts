// Descarga en el navegador un archivo que ya se bajó de la API como Blob (los endpoints privados exigen sesión,
// por eso no se puede usar un link directo).
export function descargarBlob(blob: Blob, nombreArchivo: string): void {
  const url = URL.createObjectURL(blob)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = nombreArchivo
  document.body.appendChild(enlace)
  enlace.click()
  enlace.remove()
  URL.revokeObjectURL(url)
}
