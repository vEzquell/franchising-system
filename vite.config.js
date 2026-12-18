import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { local } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            fonts: [
                local('Poppins', {
                    variants: [
                        { src: 'resources/fonts/Poppins-Regular.ttf', weight: 400 },
                        { src: 'resources/fonts/Poppins-Italic.ttf', weight: 400, style: 'italic' },
                        { src: 'resources/fonts/Poppins-Medium.ttf', weight: 500 },
                        { src: 'resources/fonts/Poppins-SemiBold.ttf', weight: 600 },
                        { src: 'resources/fonts/Poppins-Bold.ttf', weight: 700 },
                    ],
                    optimizedFallbacks: false,
                }),
            ],
        }),
        tailwindcss(),
        vue(),
    ],
    server: {
        host: '127.0.0.1',
        cors: {
            origin: 'http://franchising.com',
        },
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
