'use strict';
if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(()=>{});
const help=document.getElementById('install-help'), instructions=document.getElementById('instructions');
help?.addEventListener('click',()=>{instructions.hidden=!instructions.hidden;});
let promptEvent=null;
const install=document.getElementById('install-page')||document.getElementById('install');
window.addEventListener('beforeinstallprompt',event=>{event.preventDefault();promptEvent=event;if(install)install.hidden=false;});
install?.addEventListener('click',async()=>{if(!promptEvent)return;const p=promptEvent;promptEvent=null;install.hidden=true;await p.prompt();});
window.addEventListener('appinstalled',()=>{if(install)install.hidden=true;});
const duration=document.getElementById('duration');
duration?.addEventListener('change',()=>{for(const p of document.querySelectorAll('.plan'))p.hidden=duration.value!==''&&p.dataset.days!==duration.value;});

const serviceSearch=document.getElementById('service-search');
if(serviceSearch){
 const cards=Array.from(document.querySelectorAll('#service-list [data-service-name]'));
 const normalize=value=>value.normalize('NFKC').toLowerCase().replace(/ي/g,'ی').replace(/ك/g,'ک').replace(/[۰-۹]/g,c=>String(c.charCodeAt(0)-1776)).replace(/[٠-٩]/g,c=>String(c.charCodeAt(0)-1632));
 const filterServices=()=>{const query=normalize(serviceSearch.value.trim());let count=0;for(const card of cards){card.hidden=!normalize(card.dataset.serviceName).includes(query);if(!card.hidden)count++;}document.getElementById('service-count').textContent=count+' از '+cards.length+' اشتراک';document.getElementById('service-no-results').hidden=count!==0;};
 serviceSearch.addEventListener('input',filterServices);filterServices();
}
