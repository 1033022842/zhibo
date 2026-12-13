import {createApp,h} from 'vue'
import {createPinia} from 'pinia'
import {createRouter,createWebHistory,RouterView} from 'vue-router'
import LivePage from './pages/home/LivePage.vue'
const router=createRouter({history:createWebHistory(),routes:[
 {path:'/home/live',alias:'/ai/LiveRoom.html',component:LivePage},
 {path:'/home',beforeEnter:()=>{ location.replace('/ai/Home.html');return false },component:LivePage}
]})
createApp({render:()=>h(RouterView)}).use(createPinia()).use(router).mount('#app')
