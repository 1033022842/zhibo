import vue from '@vitejs/plugin-vue'
import jsx from '@vitejs/plugin-vue-jsx'
import path from 'node:path'
export default {
 plugins:[{name:'room-utils',enforce:'pre',resolveId(id,from){
   if(id==='@/utils'||(id==='./index' && from?.endsWith('/utils/request.ts')))return path.resolve('src/live-utils.ts')
 }},vue(),jsx()],
 resolve:{alias:[{find:/^@\/utils$/,replacement:path.resolve('src/live-utils.ts')},{find:'@',replacement:path.resolve('src')}]},
 define:{'process.env.NODE_ENV':JSON.stringify('production')}, publicDir:false,
 build:{outDir:'../ai-girl-malaysia.com/assets/live-room',emptyOutDir:false,
 lib:{entry:'src/live-entry.ts',formats:['iife'],name:'LiveRoom',fileName:()=> 'room.js',cssFileName:'room'},
 rollupOptions:{output:{inlineDynamicImports:true}}}
}



