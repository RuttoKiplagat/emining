import { createApp } from 'vue';
import { createPinia } from 'pinia';
import router from './router';
import App from './App.vue';

// Initialize the Vue application
const app = createApp(App);

// Use plugins
app.use(createPinia());
app.use(router);

// Mount application
app.mount('#app');
