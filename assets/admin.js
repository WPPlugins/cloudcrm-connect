(() => {
 'use strict';
 const root=document.querySelector('.dwo-cc-admin');if(!root)return;
 root.querySelectorAll('[data-cc-admin-form]').forEach(form=>{
  form.addEventListener('submit',event=>{if(form.dataset.busy){event.preventDefault();return;}form.dataset.busy='1';form.setAttribute('aria-busy','true');const button=event.submitter||form.querySelector('[type=submit]');if(button){button.disabled=true;button.textContent='Wird verarbeitet …';}});
  const preview=form.querySelector('[data-preview-fields]');if(!preview)return;
  function draw(){
   preview.replaceChildren();const name=document.createElement('h3');name.textContent=form.elements.form_name.value;preview.append(name);
   form.querySelectorAll('[data-field]').forEach(row=>{const mode=row.querySelector('select').value;if(mode==='hidden')return;const label=document.createElement('label');label.textContent=row.querySelector('input').value+(mode==='required'?' *':'');const field=document.createElement(row.dataset.field==='message'?'textarea':'input');field.disabled=true;field.tabIndex=-1;label.append(field);preview.append(label);});
   if(form.elements.kind.value==='quote'){const label=document.createElement('label');label.textContent='Produkt / Leistung und Menge';const field=document.createElement('input');field.placeholder='Aus freigegebenem Katalog';field.disabled=true;field.tabIndex=-1;label.append(field);preview.append(label);}
   const button=document.createElement('span');button.className='cc-button cc-button--primary';button.textContent=form.elements.kind.value==='quote'?'Angebot anfragen':'Nachricht senden';preview.append(button);const receipt=document.createElement('p');receipt.className='cc-muted';receipt.textContent='Nach Bestätigung in CloudCRM: '+form.elements.success.value;preview.append(receipt);
  }
  form.addEventListener('input',draw);form.addEventListener('change',draw);draw();
 });
 window.addEventListener('pageshow',()=>root.querySelectorAll('[data-cc-admin-form]').forEach(form=>{delete form.dataset.busy;form.removeAttribute('aria-busy');}));
})();
