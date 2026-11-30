import './bootstrap';
import '../css/app.css';

import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { createPinia } from 'pinia';
import { etiqueta } from './Utils/labels';
import CookieConsent from './Components/CookieConsent.vue';

const appName = import.meta.env.VITE_APP_NAME || 'SIGESGA';
const esAppApk = typeof navigator !== 'undefined' && /SIGESGA-APK/i.test(navigator.userAgent || '');

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => {
        const page = resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue')
        );
        return page;
    },
    setup({ el, App, props, plugin }) {
        const pinia = createPinia();

        const app = createApp({ render: () => [h(App, props), h(CookieConsent)] })
            .use(plugin)
            .use(pinia)
            .use(ZiggyVue);

        app.config.globalProperties.$etiqueta = etiqueta;

        app.mount(el);
    },
    progress: esAppApk
        ? false
        : {
            color: '#4F46E5',
            delay: 0,
        },
});
