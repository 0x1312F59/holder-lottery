import '@fontsource/press-start-2p';
import '@fontsource/vt323';
import '../css/app.css';

import { createApp } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';

import App from './App.vue';
import { startPolling } from './lib/live';
import { startSession } from './lib/session';
import DrawPage from './pages/DrawPage.vue';
import DrawsPage from './pages/DrawsPage.vue';
import HomePage from './pages/HomePage.vue';
import WinnersPage from './pages/WinnersPage.vue';

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'home', component: HomePage, meta: { title: 'Play' } },
        { path: '/winners', name: 'winners', component: WinnersPage, meta: { title: 'High scores' } },
        { path: '/draws', name: 'draws', component: DrawsPage, meta: { title: 'Replays' } },
        { path: '/draws/:draw(\\d+)', name: 'draw', component: DrawPage, props: (route) => ({ draw: Number(route.params.draw) }) },
    ],
    scrollBehavior: () => ({ top: 0 }),
});

router.afterEach((to) => {
    const title = to.meta.title ?? (to.name === 'draw' ? `Draw ${to.params.draw}` : '');
    document.title = title ? `${title} | Holder Lottery` : 'Holder Lottery';
});

startPolling();
void startSession();

createApp(App).use(router).mount('#app');
