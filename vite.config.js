import {
    defineConfig
} from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
    plugins: [
        laravel({
            // fonts.css is an entry of its own as well as an import of app.css:
            // the Filament panel links it directly, because it needs the faces
            // without the app's stylesheet on top of its own.
            input: ['resources/css/app.css', 'resources/css/fonts.css', 'resources/js/app.js'],
            refresh: [`resources/views/**/*`],
        }),
        tailwindcss(),
    ],
    server: {
        cors: true,
    },
});