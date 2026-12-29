const {JSDOM,VirtualConsole}=require('jsdom');const fs=require('fs');
let rates=0;const T=(n,c,x='')=>{if(!c)rates++;console.log((c?'ok   ':'RATE ')+n+' '+x)};
const ouvrir=f=>{const vc=new VirtualConsole();const err=[];vc.on('jsdomError',e=>{if(!/Not implemented|Could not load/.test(e.message))err.push(e.message+' '+(e.cause&&e.cause.message||''))});
 const d=new JSDOM(fs.readFileSync('apercu/'+f,'utf8'),{url:'http://localhost/x',runScripts:'dangerously',pretendToBeVisual:true,virtualConsole:vc,beforeParse(w){w.Element.prototype.scrollIntoView=()=>{};w.scrollTo=()=>{};w.fetch=()=>new Promise(()=>{});w.matchMedia=()=>({matches:false,addEventListener(){},addListener(){}});w.CSS={escape:s=>s}}});return {w:d.window,doc:d.window.document,err}};
const plat=t=>t.replace(/\s+/g,' ').trim();
(async()=>{
 let {w,doc,err}=ouvrir('facture.html');await new Promise(r=>setTimeout(r,300));
 for(const m of [1,2,3,4]){w.setModel(m,doc.querySelectorAll('.tab')[m-1]);const t=plat(doc.getElementById('invoice-wrap').textContent);
  const i=t.indexOf('Patients par acte');T('facture modèle '+m,i>=0&&/Numération/i.test(t.slice(i,i+300))&&(t.slice(i).match(/Koné Ali/g)||[]).length===2,t.slice(i,i+170));}
 T('facture sans erreur',!err.length,err.join('|'));T('lien Patients par acte',!!doc.querySelector('a[href*="/patients"]'));
 ({w,doc,err}=ouvrir('modifier.html'));await new Promise(r=>setTimeout(r,300));
 const champs=()=>[...doc.querySelectorAll('input.patient-de-ligne')].map(i=>i.name).join(' ');
 T('modifier : cases reprises',doc.querySelectorAll('#actesDesPatients input:checked').length===4,champs());
 T('modifier : patients',doc.querySelectorAll('input[name="patients[]"]').length===3);T('modifier sans erreur',!err.length,err.join('|'));
 const f=doc.getElementById('formVente');const arts=[...f.querySelectorAll('input[name$="[produit_id]"]')].map(i=>i.name+'='+i.value).join(' ');console.log('     ',arts);
 ({w,doc,err}=ouvrir('nouvelle.html'));await new Promise(r=>setTimeout(r,300));
 const cartes=doc.querySelectorAll('#grilleProduits .produit-card');T('nouvelle : actes au catalogue',cartes.length===2);
 w.ajouterAuPanier(cartes[0]);w.ajouterAuPanier(cartes[0]);w.ajouterAuPanier(cartes[1]);
 for(const n of ['Kouassi Aya','Koné Ali']){const s=doc.getElementById('saisiePatient');s.value=n;s.dispatchEvent(new w.KeyboardEvent('keydown',{key:'Enter',cancelable:true,bubbles:true}))}
 T('nouvelle : deux actes à remplir',doc.querySelectorAll('#actesDesPatients fieldset').length===2,plat(doc.getElementById('actesDesPatients').textContent));
 w.choisirVueVente('etapes');w.allerEtape(2);w.allerEtape(3);T('pas à pas : arrêté à l étape 2',doc.getElementById('formVente').dataset.pasCourant==='2',doc.getElementById('patientsManquants').textContent);
 doc.querySelectorAll('#actesDesPatients button').forEach((b,i)=>doc.querySelectorAll('#actesDesPatients button')[i].click());w.allerEtape(3);
 T('pas à pas : passe une fois coché',doc.getElementById('formVente').dataset.pasCourant==='3',champs());
 T('nouvelle : panier gardé',/patients/.test(w.localStorage.getItem('selflow_vente_panier')||''));T('nouvelle sans erreur',!err.length,err.join('|'));
 process.exit(rates?1:0);
})();
