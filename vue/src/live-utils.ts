export const _formatNumber=(value:number)=>Intl.NumberFormat('en',{notation:'compact'}).format(value)
export function _notice(message:string){
 const el=document.createElement('div')
 el.textContent=message
 el.style.cssText='position:fixed;z-index:9999;top:20%;left:50%;transform:translateX(-50%);padding:12px;border-radius:14px;background:#191920;color:white;font-size:14px'
 document.body.append(el)
 setTimeout(()=>el.remove(),3000)
}
