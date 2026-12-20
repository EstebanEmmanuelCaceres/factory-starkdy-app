/** @type {import('next').NextConfig} */
const nextConfig = {
  reactStrictMode: true,
  // Empaqueta el server y solo las dependencias usadas: la imagen de
  // producción no necesita node_modules completo.
  output: 'standalone',
  env: {
    NEXT_PUBLIC_API_URL:
      process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api',
    // ID de la app en Tiendanube: lo usa Nexo cuando el ERP se abre dentro del admin
    NEXT_PUBLIC_TIENDANUBE_APP_ID: process.env.NEXT_PUBLIC_TIENDANUBE_APP_ID || '',
  },
  async rewrites() {
    const backendUrl = process.env.INTERNAL_BACKEND_URL || 'http://backend:80'
    return [
      {
        source: '/storage/:path*',
        destination: `${backendUrl}/storage/:path*`,
      },
    ]
  },
}

module.exports = nextConfig
