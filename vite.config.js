import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import Components from 'unplugin-vue-components/vite';
import { PrimeVueResolver } from '@primevue/auto-import-resolver';

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.js',
            refresh: true,
            // Sin detectTls: el proyecto corre con `php artisan serve`
            // (http://localhost:8000) y no con Herd/Valet. Si algún día se
            // sirve con Herd, agregar aquí `detectTls: 'dtw2.0.test'`.
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        Components({
            resolvers: [
                PrimeVueResolver()
            ]
        })
    ],
    // El host y el puerto se fijan para que el archivo public/hot y el servidor
    // real nunca se desincronicen.
    server: {
        // Se escucha en IPv4: si se deja por defecto Vite puede quedar sólo en
        // ::1 y public/hot apunta a una URL IPv6 que no siempre conecta.
        host: '127.0.0.1',
        // strictPort: si 5173 está ocupado (por ejemplo, por un `pnpm dev`
        // anterior que quedó vivo) Vite falla en claro en lugar de saltar a
        // 5174 mientras Laravel sigue apuntando al 5173.
        port: 5173,
        strictPort: true,
    },
});
