import { createApp } from 'vue'
import './style.css'
import RootApp from './RootApp.vue'
import router from './router'
import { syncSessionState } from './auth/token.js'

const app = createApp(RootApp)

app.use(router)
window.addEventListener('storage', syncSessionState)
app.mount('#app')
