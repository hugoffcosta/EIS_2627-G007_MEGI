// Edit a rejected vehicle using the existing dashboard controls and SQL documents.
window.openVehicleResubmission=async function(vehicleId,role,onSaved){
    const response=await fetch('backend/api/auth.php?action=vehicle_resubmission&vehicle_id='+Number(vehicleId),{cache:'no-store'}),data=await response.json();
    if(!response.ok||!data.ok)throw Error(data.error||'Could not load vehicle.');
    const v=data.vehicle,documents=data.documents,removed=new Set();
    const dialog=document.createElement('dialog');dialog.className=role==='company'?'company-dialog company-vehicle-registration-dialog':'courier-dialog';
    const form=document.createElement('form'),title=document.createElement('h2'),grid=document.createElement('div');title.textContent='Resubmit Vehicle';grid.className=role==='company'?'company-vehicle-fields':'form-grid';
    const fields=[['vehicle_type','Vehicle Type',v.type_name,['motorcycle','car','van','truck']],['brand','Brand',v.brand],['model','Model',v.model],['vehicle_color','Color',v.color],['vehicle_year','Year',v.year],['license_plate','License Plate',v.license_plate],['fuel_type','Fuel Type',v.fuel_type==='gasoline'?'petrol':v.fuel_type,['diesel','petrol','gas','electric','hybrid']],['max_weight','Maximum Weight (kg)',v.max_weight_kg],['max_volume','Maximum Volume (m³)',v.max_vol_m3]];
    for(const [name,label,value,options] of fields){
        const group=document.createElement('label'),caption=document.createElement('span'),input=document.createElement(options?'select':'input');group.className=role==='company'?'company-vehicle-field':'form-group';caption.textContent=label+' *';input.name='vehicles[0]['+name+']';input.required=true;
        if(options)for(const value of options){const option=document.createElement('option');option.value=value;option.textContent=value==='petrol'?'Gasoline':value[0].toUpperCase()+value.slice(1);input.append(option);}
        else{input.type=['vehicle_year','max_weight','max_volume'].includes(name)?'number':'text';if(input.type==='number'){input.min=name==='vehicle_year'?'2000':'0.01';input.step=name==='vehicle_year'?'1':'0.01';if(name==='vehicle_year')input.max='2026';}else input.maxLength=name==='license_plate'?10:name==='vehicle_color'?30:50;}
        input.value=value??'';group.append(caption,input);grid.append(group);
    }
    const docs=document.createElement('div'),docTitle=document.createElement('h3');docTitle.textContent='Attached Documents';docs.append(docTitle);
    for(const doc of documents){
        const row=document.createElement('p'),link=document.createElement('a'),remove=document.createElement('button');link.href='backend/api/vehicle_document.php?id='+doc.document_id;link.target='_blank';link.rel='noopener';link.textContent=doc.file_name+' ('+doc.document_kind+')';remove.type='button';remove.className=role==='company'?'table-action':'remove-file-button';remove.textContent='Remove';
        remove.addEventListener('click',()=>{if(removed.has(Number(doc.document_id))){removed.delete(Number(doc.document_id));remove.textContent='Remove';link.style.textDecoration='';}else{removed.add(Number(doc.document_id));remove.textContent='Undo removal';link.style.textDecoration='line-through';}});row.append(link,document.createTextNode(' '),remove);docs.append(row);
    }
    const uploads=document.createElement('div');uploads.className=grid.className;
    for(const kind of ['registration','inspection','insurance']){
        const label=document.createElement('div'),caption=document.createElement('span'),input=document.createElement('input'),choose=document.createElement('button'),summary=document.createElement('span'),clear=document.createElement('button');
        label.className=role==='company'?'company-vehicle-field':'form-group';caption.textContent=kind[0].toUpperCase()+kind.slice(1)+' certificate';input.type='file';input.name='vehicles[0][vehicle_'+kind+'_document]';input.accept='.pdf,.jpg,.jpeg,.png';input.dataset.documentKind=kind;input.hidden=true;input.style.display='none';
        choose.type='button';choose.className=role==='company'?'company-back-button':'back-button';choose.textContent='Choose file';choose.setAttribute('aria-label','Choose '+kind+' certificate');choose.addEventListener('click',()=>input.click());
        summary.textContent='No file selected';summary.style.overflowWrap='anywhere';summary.setAttribute('aria-live','polite');
        clear.type='button';clear.className=role==='company'?'table-action':'remove-file-button';clear.textContent='Remove new file';clear.hidden=true;
        input.addEventListener('change',()=>{clear.hidden=!input.files.length;summary.textContent=input.files[0]?.name||'No file selected';});
        clear.addEventListener('click',()=>{input.value='';clear.hidden=true;summary.textContent='No file selected';});label.append(caption,input,choose,summary,clear);uploads.append(label);
    }
    const feedback=document.createElement('p');feedback.className=role==='company'?'company-form-error':'profile-feedback';feedback.setAttribute('role','status');
    const actions=document.createElement('div');actions.className=role==='company'?'company-dialog-actions':'dialog-actions';const cancel=document.createElement('button'),save=document.createElement('button');cancel.type='button';cancel.className=role==='company'?'company-back-button':'back-button';cancel.textContent='Cancel';save.type='submit';save.className=role==='company'?'company-primary-button':'next-button';save.textContent='Resubmit Vehicle';actions.append(cancel,save);
    let busy=false;cancel.addEventListener('click',()=>{if(!busy)dialog.close();});dialog.addEventListener('cancel',e=>{if(busy)e.preventDefault();});dialog.addEventListener('close',()=>dialog.remove());
    form.append(title,grid,docs,uploads,feedback,actions);dialog.append(form);document.body.append(dialog);dialog.showModal();
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(busy||!form.reportValidity())return;
        for(const input of uploads.querySelectorAll('input')){
            if(!input.files.length&&!documents.some(doc=>doc.document_kind===input.dataset.documentKind&&!removed.has(Number(doc.document_id)))){feedback.textContent='Keep or upload the required '+input.dataset.documentKind+' certificate.';return;}
        }
        const body=new FormData(form);body.append('vehicle_id',String(vehicleId));body.append('remove_document_ids',JSON.stringify([...removed]));
        busy=true;save.disabled=true;cancel.disabled=true;feedback.textContent='Submitting for staff review...';
        try{const response=await fetch('backend/api/auth.php?action=resubmit_vehicle',{method:'POST',body}),result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not resubmit vehicle.');dialog.close();await onSaved();}
        catch(error){feedback.textContent=error.message;}finally{busy=false;save.disabled=false;cancel.disabled=false;}
    });
};

// Database-backed profile helpers; no personal data is saved in browser storage.
window.profileRequest=async function(action,data){
    const response=await fetch('backend/api/profile.php?action='+action,{cache:'no-store',...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
    const result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not load or save your profile.');return result;
};
window.addProfileFields=function(form,fields){
    const container=form.querySelector('.form-grid')||form;
    for(const [name,label,type='text'] of fields){
        if(form.querySelector('[name="'+name+'"]')||form.querySelector('[data-profile-extra="'+name+'"]'))continue;
        const group=document.createElement('div');group.className='form-group';
        const caption=document.createElement('label'),input=document.createElement('input');
        input.id=form.id+'-'+name;input.name=name;input.type=type;input.dataset.profileExtra=name;caption.htmlFor=input.id;caption.textContent=label;
        if(type==='password')input.autocomplete=name==='current_password'?'current-password':'new-password';
        group.append(caption,input);container.append(group);
    }
};
window.profileExtraData=form=>Object.fromEntries(Array.from(form.querySelectorAll('[data-profile-extra]')).map(input=>[input.name,input.value]));
window.fillProfileExtras=function(form,profile){for(const input of form.querySelectorAll('[data-profile-extra]'))input.value=input.type==='password'?'':profile[input.name]||'';};

// Closure belongs to the authenticated account and never uses browser-stored identity.
window.setupAccountClosure=function(root,role,independent=false){
    if(!root||root.querySelector('[data-account-danger-zone]'))return;
    const zone=document.createElement('section');zone.dataset.accountDangerZone='';zone.style.cssText='margin-top:24px;padding-top:16px;border-top:1px solid var(--line);';
    const title=document.createElement('h3');title.textContent='Danger Zone';
    const notice=document.createElement('p');notice.textContent='Permanently close your account.';
    const open=document.createElement('button');open.type='button';open.className='back-button';open.textContent='Close Account';open.style.cssText='background:var(--danger);border-color:var(--danger);color:var(--white);';
    const dialog=document.createElement('dialog');dialog.className=role==='company'?'company-dialog':'courier-dialog';
    dialog.setAttribute('aria-labelledby','close-account-title');
    const form=document.createElement('form'),heading=document.createElement('h2');heading.id='close-account-title';heading.textContent='Close Account';
    const warning=document.createElement('p');warning.textContent='This action is permanent. Your account will be closed and you will be signed out.'+(role==='company'?' All affiliated courier accounts will also be closed and company vehicles retired.':independent?' Your personal vehicles will also be retired.':'');
    const group=document.createElement('div');group.className='form-group';const label=document.createElement('label'),reason=document.createElement('textarea');reason.id='close-account-reason';reason.name='reason';reason.maxLength=1000;reason.rows=3;label.htmlFor=reason.id;label.textContent='Reason (optional)';group.append(label,reason);
    const error=document.createElement('p');error.className='field-error';error.setAttribute('role','status');
    const actions=document.createElement('div');actions.className='dialog-actions';
    const cancel=document.createElement('button');cancel.type='button';cancel.className='back-button';cancel.textContent='Cancel';
    const confirm=document.createElement('button');confirm.type='submit';confirm.className='next-button';confirm.textContent='Close Account';confirm.style.cssText='background:var(--danger);border-color:var(--danger);color:var(--white);';
    let saving=false;
    cancel.addEventListener('click',()=>{if(!saving)dialog.close();});
    dialog.addEventListener('cancel',event=>{if(saving)event.preventDefault();});
    open.addEventListener('click',()=>{reason.value='';error.textContent='';dialog.showModal();});
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(saving||!form.reportValidity())return;
        saving=true;confirm.disabled=true;cancel.disabled=true;error.textContent='';
        try{const result=await profileRequest('close',{confirmed:true,reason:reason.value.trim()});window.location.replace(result.redirect);}
        catch(failure){error.textContent=failure.message;saving=false;confirm.disabled=false;cancel.disabled=false;}
    });
    actions.append(cancel,confirm);form.append(heading,warning,group,error,actions);dialog.append(form);document.body.append(dialog);zone.append(title,notice,open);root.append(zone);
};

(async () => {
'use strict';
document.documentElement.style.visibility = 'hidden';
let courierUser;
try {
    const response = await fetch('backend/api/auth.php?action=me', {cache:'no-store'});
    const data = await response.json();
    if (!response.ok || !data.ok || data.user.role !== 'courier' || !data.user.courier_id) {
        window.location.replace('Login_Courier_HTML.html');return;
    }
    courierUser = data.user;
} catch {window.location.replace('Login_Courier_HTML.html');return;}
const courierCode = 'CR-' + String(courierUser.courier_id).padStart(5, '0');
document.querySelectorAll('[data-name]').forEach(node => node.textContent = courierUser.name);
document.querySelectorAll('[data-first-name]').forEach(node => node.textContent = courierUser.name.split(/\s+/)[0] + '.');
document.querySelectorAll('[data-initials]').forEach(node => node.textContent = courierUser.name.split(/\s+/).map(part => part[0]).slice(0, 2).join('').toUpperCase());
document.querySelectorAll('[data-courier-id]').forEach(node => node.textContent = courierCode);
const profileValues = {name:courierUser.name,email:courierUser.email,phone:courierUser.phone,nif:courierUser.nif,birth:courierUser.birth_date?.split('-').reverse().join('-'),citizen:courierUser.cc_number,address:courierUser.address,postal:courierUser.postal_code,city:courierUser.city||'',iban:courierUser.iban};
document.querySelectorAll('[data-value]').forEach(node => {if(Object.hasOwn(profileValues,node.dataset.value))node.textContent=profileValues[node.dataset.value]||'';});
function paintCourierPhoto(){if(courierUser.photo_url)document.querySelectorAll('[data-photo]').forEach(image=>{image.src=courierUser.photo_url+(courierUser.photo_url.includes('?')?'&':'?')+'v='+Date.now();image.hidden=false;image.previousElementSibling?.setAttribute('hidden','');});}
paintCourierPhoto();
setupAccountClosure(document.getElementById('profile'),'courier',courierUser.company_id==null);
let courierFleetGeneration=0,courierVehicleRemoving=false;
async function refreshCourierFleet(force=false){
if(courierVehicleRemoving&&force!==true)return;
const generation=++courierFleetGeneration;
const fleetList=document.querySelector('.fleet-list');
try {
    const response=await fetch('backend/api/orders.php?action=fleet',{cache:'no-store'}),data=await response.json();
    if(!response.ok||!data.ok)throw Error(data.error||'Could not load your fleet.');
    if(generation!==courierFleetGeneration)return;
    fleetList.replaceChildren();
    for(const vehicle of data.vehicles){
        const card=document.createElement('article');card.className='fleet-vehicle';
        card.dataset.vehicleId=String(vehicle.vehicle_id);card.dataset.approved=String(vehicle.approval_status==='approved'&&['available','in_use'].includes(vehicle.operational_status));
        card.dataset.maxWeight=String(vehicle.max_weight_kg);card.dataset.maxVolume=String(vehicle.max_vol_m3);
        const identity=document.createElement('div');identity.className='vehicle-identity';
        const name=document.createElement('h3');name.textContent=[vehicle.brand,vehicle.model].filter(Boolean).join(' ');
        const plate=document.createElement('p');plate.className='plate';plate.textContent=vehicle.license_plate;
        const badge=document.createElement('span');badge.className='status-badge';badge.textContent=vehicle.approval_status;
        const capacity=document.createElement('p');capacity.className='vehicle-capacity';capacity.textContent=vehicle.max_weight_kg+' kg · '+vehicle.max_vol_m3+' m³';
        if(courierUser.company_id==null&&vehicle.approval_status==='approved'&&vehicle.operational_status!=='inactive'){
            const remove=document.createElement('button');remove.type='button';remove.className='remove-file-button';remove.textContent='Remove Vehicle';
            remove.addEventListener('click',async()=>{
                if(courierVehicleRemoving)return;
                if(!window.confirm('Remove '+vehicle.license_plate+'? The vehicle will be deactivated and its delivery history preserved.'))return;
                const reason=window.prompt('Reason for removal:','Removed by independent courier');if(reason===null)return;
                if(!reason.trim()){window.alert('Please provide a reason for removal.');return;}
                courierVehicleRemoving=true;remove.disabled=true;
                try{
                    const response=await fetch('backend/api/fleet.php?action=remove_vehicle',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({vehicle_id:vehicle.vehicle_id,reason:reason.trim()})}),result=await response.json();
                    if(!response.ok||!result.ok)throw Error(result.error||'Could not remove your vehicle.');
                    courierFleetGeneration++;card.remove();window.dispatchEvent(new CustomEvent('cms:fleet-updated'));
                    await refreshCourierFleet(true);
                }catch(error){window.alert(error.message);}finally{courierVehicleRemoving=false;remove.disabled=false;}
            });
            capacity.append(document.createElement('br'),remove);
        }
        if(courierUser.company_id==null&&vehicle.approval_status==='rejected'&&!vehicle.deleted_at&&!vehicle.blocked_at){
            const resubmit=document.createElement('button');resubmit.type='button';resubmit.className='remove-file-button';resubmit.textContent='Resubmit Vehicle';
            resubmit.addEventListener('click',async()=>{try{await openVehicleResubmission(vehicle.vehicle_id,'courier',async()=>{location.hash='fleet';await refreshCourierFleet(true);window.dispatchEvent(new CustomEvent('cms:fleet-updated'));});}catch(error){window.alert(error.message);}});
            capacity.append(document.createElement('br'),resubmit);
        }
        identity.append(badge,name,plate);card.append(identity,capacity);fleetList.append(card);
    }
    if(!data.vehicles.length)fleetList.textContent='No vehicles are assigned to your account or company.';
} catch(error){if(generation===courierFleetGeneration)fleetList.textContent=error.message;}
window.dispatchEvent(new CustomEvent('cms:fleet-updated'));
}
await refreshCourierFleet();
window.addEventListener('focus',refreshCourierFleet);
setInterval(()=>{if(!document.hidden)refreshCourierFleet();},15000);
document.documentElement.style.visibility = '';

// Sprint 2: o logout termina também a sessão no servidor
document.addEventListener('click', async event => {
  const logout = event.target.closest('.account-dropdown a[href="menu_login.html"]');
  if (!logout) return;
  event.preventDefault();
  try { await fetch('backend/api/auth.php?action=logout', { method: 'POST' }); } catch {}
  window.location.href = 'menu_login.html';
});

// Notifications describe actions in this page session; no persistent storage or server delivery.
(() => {
    'use strict';
    const menu=document.getElementById('notifications-menu');
    const toggle=document.getElementById('notifications-toggle');
    const list=document.getElementById('notifications-list');
    const clear=document.getElementById('clear-notifications');
    let items=[],sequence=0;
    function node(tag,className,text) {
        const element=document.createElement(tag);
        element.className=className;if(text!==undefined)element.textContent=text;
        return element;
    }
    function icon(type) {
        const paths={order:'m12 3 9 5-9 5-9-5 9-5Zm-9 5v10l9 5 9-5V8M12 13v10',status:'M12 3a9 9 0 1 0 9 9M8 12l3 3 9-10',sos:'m12 3 10 18H2L12 3Zm0 6v5m0 3v1',profile:'M20 21v-2a7 7 0 0 0-14 0v2M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',close:'M6 6l12 12M18 6 6 18'};
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');
        const path=document.createElementNS('http://www.w3.org/2000/svg','path');
        path.setAttribute('d',paths[type]||paths.order);svg.append(path);return svg;
    }
    function renderNotifications() {
        const unread=items.filter(item=>!item.read).length;
        const badge=document.getElementById('notifications-badge');
        badge.textContent=unread>9?'9+':String(unread);badge.hidden=unread===0;
        toggle.setAttribute('aria-label',`Notifications, ${unread} unread`);
        document.getElementById('notifications-total').textContent=String(items.length);
        document.getElementById('notifications-empty').hidden=items.length>0;clear.disabled=!items.length;
        const fragment=document.createDocumentFragment();
        for(const item of items) {
            const row=node('li',`notification-item${item.read?'':' is-unread'}`);
            const open=node('button','notification-open');open.type='button';
            const mark=node('span',`notification-icon notification-icon-${item.type}`);mark.append(icon(item.type));
            const body=node('span','notification-body');
            const time=node('time','notification-time',new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}).format(item.date));
            time.dateTime=item.date.toISOString();
            body.append(node('strong','notification-title',item.title),node('span','notification-message',item.message),time);
            if(item.orderId)body.append(node('span','notification-action','View order details'));
            open.append(mark,body);
            open.addEventListener('click',()=>{
                item.read=true;menu.open=false;renderNotifications();
                window.dispatchEvent(new CustomEvent('cms:notification-open',{detail:{target:item.target,orderId:item.orderId}}));
            });
            const remove=node('button','notification-remove');remove.type='button';
            remove.setAttribute('aria-label',`Delete notification: ${item.title}`);remove.title='Delete notification';remove.append(icon('close'));
            remove.addEventListener('click',event=>{
                event.stopPropagation();
                items=items.filter(existing=>existing.id!==item.id);renderNotifications();
                (list.querySelector('button')||toggle).focus();
            });
            row.append(open,remove);fragment.append(row);
        }
        list.replaceChildren(fragment);
    }
    window.addEventListener('cms:notification',event=>{
        const detail=event.detail;
        if(!detail||typeof detail.title!=='string'||typeof detail.message!=='string')return;
        const target=['home','orders','profile','fleet','register-vehicle','sos'].includes(detail.target)?detail.target:'home';
        items.unshift({id:++sequence,title:detail.title,message:detail.message,type:detail.type||'order',target,orderId:detail.orderId||null,date:new Date(),read:menu.open});
        renderNotifications();
        document.getElementById('notification-announcement').textContent=`${detail.title}. ${detail.message}`;
    });
    clear.addEventListener('click',()=>{items=[];renderNotifications();toggle.focus();});
    menu.addEventListener('toggle',()=>{if(menu.open){items.forEach(item=>{item.read=true;});renderNotifications();}});
    document.addEventListener('click',event=>{if(menu.open&&!menu.contains(event.target))menu.open=false;});
    document.addEventListener('keydown',event=>{if(event.key==='Escape'&&menu.open){menu.open=false;toggle.focus();}});
    renderNotifications();
})();

(() => {
    'use strict';

    // Multi-vehicle requests are submitted to SQL for staff approval.
    function mountVehicleBatch(root) {
        const list=root.querySelector('[data-vehicle-list]');
        const template=list.querySelector('.vehicle-batch-card').cloneNode(true);
        const optional=root.hasAttribute('data-optional-vehicles');
        let nextIndex=0;
        const cards=()=>[...list.children];
        function refresh() {
            cards().forEach((card,index)=>{
                card.querySelector('[data-vehicle-heading]').textContent=`Vehicle ${index+1}`;
                card.querySelector('[data-remove-vehicle]').disabled=!optional&&cards().length===1;
            });
            root.querySelector('[data-vehicle-count]').textContent=`${cards().length} vehicle${cards().length===1?'':'s'} in this request`;
        }
        function prepare(card,initial=false) {
            const index=nextIndex++;
            const ids=new Map();
            card.dataset.vehicleIndex=String(index);
            card.querySelectorAll('input[name],select[name]').forEach(field=>{
                const key=field.id||field.name;
                field.dataset.vehicleField=key;
                const name=field.name.replace(/\[\]$/,'');
                field.name=`vehicles[${index}][${name}]${field.multiple?'[]':''}`;
                if(!initial) {
                    if(field.type==='radio'||field.type==='checkbox')field.checked=false;
                    else field.value='';
                }
            });
            card.querySelectorAll('[id]').forEach(node=>{
                const old=node.id;
                const id=index===0?old:`${old}-vehicle-${index}`;
                ids.set(old,id);node.id=id;
            });
            card.querySelectorAll('[for],[aria-labelledby],[aria-describedby],[aria-controls]').forEach(node=>{
                for(const attr of ['for','aria-labelledby','aria-describedby','aria-controls']) {
                    if(node.hasAttribute(attr))node.setAttribute(attr,node.getAttribute(attr).split(/\s+/).map(id=>ids.get(id)||id).join(' '));
                }
            });
            return card;
        }
        prepare(list.firstElementChild,true);
        root.querySelector('[data-add-vehicle]').addEventListener('click',()=>{
            const card=prepare(template.cloneNode(true));
            list.append(card);refresh();
            root.dispatchEvent(new CustomEvent('cms:vehicle-added',{detail:{card},bubbles:true}));
            card.querySelector('input,select').focus();
        });
        root.addEventListener('click',event=>{
            const button=event.target.closest('[data-remove-vehicle]');
            if(!button||button.disabled)return;
            const card=button.closest('.vehicle-batch-card');
            root.dispatchEvent(new CustomEvent('cms:vehicle-removed',{detail:{card},bubbles:true}));
            card.remove();refresh();root.querySelector('[data-add-vehicle]').focus();
        });
        refresh();
        return {root,cards,records(){
            return cards().map(card=>{
                const record={};
                card.querySelectorAll('input[name],select[name]').forEach(field=>{
                    const key=field.dataset.vehicleField;
                    if(field.type==='radio'){if(field.checked)record[key]=field.value;}
                    else if(field.type==='file')record[key]=[...field.files];
                    else record[key]=field.value.trim();
                });
                return record;
            }).filter(record=>Object.values(record).some(value=>Array.isArray(value)?value.length:!!value));
        }};
    }
    function isDuplicateVehiclePlate(field) {
        if(field.dataset.vehicleField!=='license-plate'||!field.value.trim())return false;
        const plate=field.value.trim().toUpperCase();
        return [...field.form.querySelectorAll('[data-vehicle-field="license-plate"]')].some(other=>other!==field&&other.value.trim().toUpperCase()===plate);
    }

    const vehicleIds = new Set(['brand', 'model', 'vehicle-color', 'vehicle-year', 'license-plate', 'fuel', 'max-weight', 'max-volume']);
    const letters = {
        brand: 'The brand may only contain letters and spaces.',
        'vehicle-color': 'The colour may only contain letters and spaces.'
    };
    const lettersPattern = /[^\p{L}\p{M} ]/u;
    const platePattern = /^(?:[A-Z]{2}|[0-9]{2})-(?:[A-Z]{2}|[0-9]{2})-(?:[A-Z]{2}|[0-9]{2})$/i;

    function errorElement(field) {
        const id = `${field.id || field.name}-error`;
        let error = document.getElementById(id);
        if (!error) {
            error = document.createElement('p');
            error.id = id;
            error.className = 'field-error';
            error.setAttribute('aria-live', 'polite');
            const container = field.closest('.form-group, .document-upload-card, .documents-upload-area, .vehicle-type-section') || field.parentElement;
            container.append(error);
        }
        const descriptions = new Set((field.getAttribute('aria-describedby') || '').split(' ').filter(Boolean));
        descriptions.add(id);
        field.setAttribute('aria-describedby', [...descriptions].join(' '));
        return error;
    }

    function showError(field, message) {
        field.setCustomValidity(message);
        field.setAttribute('aria-invalid', String(Boolean(message)));
        errorElement(field).textContent = message;
        if (field.type === 'file') field.form?.querySelector(`label[for="${field.id}"]`)?.classList.toggle('invalid-upload', Boolean(message));
    }

    function latestAdultBirthDate(today = new Date()) {
        const year = today.getFullYear() - 18;
        return new Date(year, today.getMonth(), Math.min(today.getDate(), new Date(year, today.getMonth() + 1, 0).getDate()));
    }

    function fileMessage(field) {
        if (!field.files.length) return field.required ? 'Select the required documents.' : '';
        const photo = field.id === 'profile-photo';
        const extensions = photo ? /\.(jpe?g|png)$/i : /\.(pdf|jpe?g|png)$/i;
        if ([...field.files].some(file => !extensions.test(file.name))) return 'Invalid file format. Use ' + (photo ? 'JPG or PNG.' : 'PDF, JPG or PNG.');
        if (photo && field.files[0].size > 5 * 1024 * 1024) return 'The photo must not exceed 5 MB.';
        return '';
    }

    // null means that this field belongs to another part of the form.
    function vehicleMessage(field) {
        const key=field.dataset.vehicleField||field.id;
        if (field.type === 'file') return fileMessage(field);
        if (key === 'vehicle_type') return !field.required || field.closest('.vehicle-batch-card').querySelector('input[type=radio]:checked') ? '' : 'Select a vehicle type.';
        if (!vehicleIds.has(key)) return null;
        if (!field.value.trim()) return field.required ? 'This field is required.' : '';
        if (isDuplicateVehiclePlate(field)) return 'This license plate is already included in this request.';
        if (letters[key] && lettersPattern.test(field.value)) return letters[key];
        if (key === 'license-plate' && !platePattern.test(field.value)) return 'The licence plate must use the XX-XX-XX format. Each pair must contain two letters or two numbers (e.g. AA-12-BB).';
        if (field.hasAttribute('data-digits') && !/^[0-9]+$/.test(field.value)) return 'Enter digits only (0–9).';
        if (key === 'vehicle-year' && (!/^\d{4}$/.test(field.value) || Number(field.value) < 2000 || Number(field.value) > 2026)) return 'Enter a four-digit year between 2000 and 2026.';
        if (['max-weight', 'max-volume'].includes(key) && Number(field.value) <= 0) return 'Enter a capacity greater than zero.';
        if (field.validity.patternMismatch) return 'Complete this field using the indicated format.';
        return '';
    }

    function formatLicensePlate(value, previous, caret, inputType = '') {
        if (/[^a-z0-9-]/i.test(value)) return null;
        const deleting = inputType.startsWith('delete');
        let characters = value.replace(/-/g, '').toUpperCase();
        let beforeCaret = value.slice(0, caret).replace(/-/g, '').length;
        if (deleting && value !== previous && characters === previous.replace(/-/g, '').toUpperCase()) {
            const index = beforeCaret - (inputType.includes('Backward') ? 1 : 0);
            if (index >= 0 && index < characters.length) {
                characters = characters.slice(0, index) + characters.slice(index + 1);
                if (inputType.includes('Backward')) beforeCaret--;
            }
        }
        characters = characters.slice(0, 6);
        let formatted = characters.match(/.{1,2}/g)?.join('-') || '';
        if (!deleting && (characters.length === 2 || characters.length === 4)) formatted += '-';
        let position = 0, count = 0;
        while (position < formatted.length && count < beforeCaret) {
            if (formatted[position] !== '-') count++;
            position++;
        }
        if (!deleting && formatted[position] === '-') position++;
        return {value: formatted, caret: position};
    }

    function vehicleInput(field, event, previous) {
        const key=field.dataset.vehicleField||field.id;
        if (letters[key] && lettersPattern.test(field.value)) return letters[key];
        if (key === 'license-plate') {
            const formatted = formatLicensePlate(field.value, previous, field.selectionStart ?? field.value.length, event.inputType);
            if (!formatted) return 'Enter letters and numbers only. Hyphens are added automatically.';
            field.value = formatted.value;
            field.setSelectionRange(formatted.caret, formatted.caret);
        }
        if (vehicleIds.has(key) && field.hasAttribute('data-digits') && /[^0-9]/.test(field.value)) return 'Enter digits only (0–9).';
        return '';
    }

    function focusInput(field) {
        if (field.type === 'file') field.form.querySelector(`label[for="${field.id}"]`).focus();
        else if (field.type === 'radio') field.closest('.vehicle-option').focus();
        else field.focus();
    }

    function setupKeyboard(form) {
        form.querySelectorAll('.documents-upload-box, .vehicle-option').forEach(label => {
            label.tabIndex = 0;
            label.addEventListener('keydown', event => {
                if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); label.click(); }
            });
        });
    }

    function setupUploads(form) {
        form.querySelectorAll('input[type="file"]').forEach(field => {
            const summary = document.createElement('p');
            summary.className = 'selected-files'; summary.setAttribute('aria-live', 'polite');
            field.after(summary);
            const remove = document.createElement('button');
            remove.type = 'button'; remove.className = 'remove-file-button';
            const photo = field.id === 'profile-photo';
            remove.textContent = photo ? 'Remove photo' : 'Remove file';
            summary.after(remove);
            remove.addEventListener('click', () => { field.value = ''; field.dispatchEvent(new Event('change', {bubbles: true})); });
            const update = () => {
                summary.textContent = field.files.length ? [...field.files].map(file => file.name).join(', ') : (photo ? 'No photo selected.' : 'No file selected.');
                remove.hidden = !field.files.length;
            };
            field.addEventListener('change', update); update();
        });
    }

    function bindFields(fields, {validate, previous = new WeakMap()}) {
        fields.forEach(field => {
            errorElement(field); previous.set(field, field.value);
            field.addEventListener('blur', () => validate(field));
            field.addEventListener('input', event => {
                const error = vehicleInput(field, event, previous.get(field));
                if (error) { field.value = previous.get(field); showError(field, error); return; }
                previous.set(field, field.value); validate(field);
            });
            field.addEventListener('change', () => {
                if (field.type === 'radio') fields.filter(item => item.name === field.name).forEach(validate);
                else validate(field);
            });
        });
    }

    function setupVehicleForm(form) {
        const batch=mountVehicleBatch(form.querySelector('[data-vehicle-batch]'));
        const fields = [...form.querySelectorAll('input[name], select')];
        const validate = field => {
            field.setCustomValidity('');
            const message = vehicleMessage(field) ?? '';
            showError(field, message); return !message;
        };
        bindFields(fields, {validate});
        setupKeyboard(form); setupUploads(form);
        batch.root.addEventListener('cms:vehicle-added',event=>{
            const card=event.detail.card,added=[...card.querySelectorAll('input[name],select')];
            fields.push(...added);bindFields(added,{validate});setupKeyboard(card);setupUploads(card);
        });
        batch.root.addEventListener('cms:vehicle-removed',event=>{
            for(let index=fields.length-1;index>=0;index--)if(event.detail.card.contains(fields[index]))fields.splice(index,1);
        });
        const registrationFeedback=document.createElement('p');registrationFeedback.className='profile-feedback';registrationFeedback.setAttribute('role','status');form.append(registrationFeedback);
        let submitting=false;
        form.addEventListener('submit', async event => {
            event.preventDefault();if(submitting)return;
            const invalid = fields.filter(field => !validate(field));
            if (invalid.length) { focusInput(invalid[0]); return; }
            const payload=new FormData(form),button=form.querySelector('button[type="submit"]');
            submitting=true;if(button)button.disabled=true;registrationFeedback.textContent='Submitting vehicles for staff review…';
            try {
                const response=await fetch('backend/api/auth.php?action=register_vehicle',{method:'POST',body:payload}),data=await response.json();
                if(!response.ok||!data.ok)throw Error(data.error||'Could not submit the vehicles.');
                const message=data.vehicles+' vehicle(s) saved and sent for staff approval. They remain unavailable until approved.';
                registrationFeedback.textContent=message;
                document.getElementById('courier-vehicle-success-message').textContent=message;
                document.getElementById('courier-vehicle-registration-success').showModal();
                form.reset();form.querySelectorAll('input[type="file"]').forEach(field=>field.dispatchEvent(new Event('change',{bubbles:true})));
                await refreshCourierFleet();
                window.dispatchEvent(new CustomEvent('cms:notification',{detail:{type:'vehicle',title:'Vehicle request submitted',message,target:'fleet'}}));
            }catch(error){registrationFeedback.textContent=error.message||'Could not reach the server.';}
            finally{submitting=false;if(button)button.disabled=false;}
        });
    }

    document.querySelectorAll('[data-close-dialog]').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));
    if (document.getElementById('profile-edit-form')) {
    const editor = document.getElementById('profile-editor');
    const form = document.getElementById('profile-edit-form');
    addProfileFields(form,[['iban','IBAN'],['current_password','Current password','password'],['new_password','New password','password'],['confirm_password','Confirm password','password']]);
    addProfileFields(form,[['base_lat','Latitude'],['base_long','Longitude']]);
    const baseLatitude=form.elements.namedItem('base_lat'),baseLongitude=form.elements.namedItem('base_long');
    baseLatitude.readOnly=true;baseLongitude.readOnly=true;
    const baseStatus=document.createElement('p');baseStatus.className='field-hint';baseStatus.setAttribute('role','status');baseStatus.setAttribute('aria-live','polite');
    baseLongitude.closest('.form-group').after(baseStatus);
    window.bindCourierBaseCoordinates({address:form.elements.namedItem('address'),postal:form.elements.namedItem('postal'),city:form.elements.namedItem('city'),latitude:baseLatitude,longitude:baseLongitude,status:baseStatus});

    fillProfileExtras(form,courierUser);
    const editFeedback=document.createElement('p');editFeedback.setAttribute('role','status');form.append(editFeedback);
    const birth = form.elements.namedItem('birth');
    const profilePostal=form.elements.namedItem('postal'),profileDistrict=form.elements.namedItem('city');
    const profilePostalStatus=document.getElementById('profile-postal-status'),profilePostalRetry=document.getElementById('profile-postal-retry');
    const profileDistricts=['Aveiro','Beja','Braga','Bragança','Castelo Branco','Coimbra','Évora','Faro','Guarda','Leiria','Lisboa','Portalegre','Porto','Santarém','Setúbal','Viana do Castelo','Vila Real','Viseu'];
    const profilePostalCache=new Map();
    let profilePostalTimer,profilePostalController,profilePostalRequest=0,profilePostalCode=null,profilePostalPending=null;
    function cancelProfilePostalLookup() {
        clearTimeout(profilePostalTimer);profilePostalTimer=null;
        profilePostalController?.abort();profilePostalController=null;
        profilePostalRequest++;profilePostalPending=null;
    }
    async function fetchProfileDistrict(code,request) {
        const controller=new AbortController();profilePostalController=controller;
        let timedOut=false;
        const timeout=setTimeout(()=>{timedOut=true;controller.abort();},12000);
        try {
            const response=await fetch(`https://json.geoapi.pt/cp/${encodeURIComponent(code)}`,{signal:controller.signal,credentials:'omit',referrerPolicy:'no-referrer'});
            if(!response.ok){const error=new Error('Postal lookup failed');error.status=response.status;throw error;}
            const data=await response.json(),name=data.Distrito||data.distrito;
            const normalize=value=>value.normalize('NFD').replace(/\p{M}/gu,'').trim().toLowerCase();
            const district=typeof name==='string'?profileDistricts.find(value=>normalize(value)===normalize(name)):null;
            if(!district)throw new Error('Invalid district response');
            if(request!==profilePostalRequest||profilePostal.value!==code)return;
            profilePostalCache.set(code,district);profileDistrict.value=district;
            profilePostalStatus.textContent=`District filled automatically: ${district}.`;profilePostalRetry.hidden=true;
        } catch(error) {
            if(request!==profilePostalRequest||profilePostal.value!==code)return;
            profileDistrict.value='';profilePostalRetry.hidden=false;
            profilePostalStatus.textContent=error.status===429?'The postal service query limit was reached. Try again later; you can save without a district.':error.status===404?'Postal code not found. Check the code or save without a district.':timedOut?'The postal service took too long to respond. Retry or save without a district.':'Could not obtain a valid district from the postal service. Retry or save without a district.';
        } finally {clearTimeout(timeout);if(profilePostalController===controller)profilePostalController=null;}
    }
    function startProfilePostalLookup() {
        clearTimeout(profilePostalTimer);profilePostalTimer=null;
        if(!profilePostalPending)profilePostalPending=fetchProfileDistrict(profilePostalCode,profilePostalRequest);
        return profilePostalPending;
    }
    function scheduleProfilePostalLookup(force=false) {
        const code=profilePostal.value;
        if(code===profilePostalCode&&!force)return;
        cancelProfilePostalLookup();profilePostalCode=code;
        profileDistrict.value='';profilePostalStatus.textContent='';profilePostalRetry.hidden=true;
        if(!/^\d{4}-\d{3}$/.test(code))return;
        if(profilePostalCache.has(code)) {
            profileDistrict.value=profilePostalCache.get(code);
            profilePostalStatus.textContent=`District filled automatically: ${profileDistrict.value}.`;return;
        }
        profilePostalStatus.textContent='Looking up district…';
        profilePostalTimer=setTimeout(startProfilePostalLookup,350);
    }
    profilePostal.addEventListener('input',()=>scheduleProfilePostalLookup());
    profilePostal.addEventListener('change',()=>scheduleProfilePostalLookup());
    profilePostalRetry.addEventListener('click',()=>{scheduleProfilePostalLookup(true);if(profilePostalTimer)startProfilePostalLookup();});
    editor.addEventListener('close',()=>{cancelProfilePostalLookup();profilePostalCode=null;});
    document.querySelectorAll('[data-open-profile]').forEach(button => button.addEventListener('click', async () => {
        try{courierUser={...courierUser,...(await profileRequest('me')).profile};const values={...courierUser,postal:courierUser.postal_code,birth:courierUser.birth_date?.split('-').reverse().join('-'),citizen:courierUser.cc_number};document.querySelectorAll('[data-value]').forEach(node=>{if(Object.hasOwn(values,node.dataset.value))node.textContent=values[node.dataset.value]||'';});}catch(error){document.getElementById('profile-feedback').textContent=error.message;return;}
        fillProfileExtras(form,courierUser);editFeedback.textContent='';
        form.querySelectorAll('input:not([data-profile-extra])').forEach(input => {
            const current = document.querySelector(`[data-value="${input.name}"]`).textContent;
            input.value = input.name === 'birth' ? current.split('-').reverse().join('-') : current;
        });
        form.querySelectorAll('input').forEach(input=>{input.setCustomValidity('');input.removeAttribute('aria-invalid');});
        form.querySelectorAll('.field-error').forEach(error=>{error.textContent='';});
        cancelProfilePostalLookup();profilePostalCode=null;
        if(/^\d{4}-\d{3}$/.test(profilePostal.value)&&profileDistrict.value.trim())profilePostalCache.set(profilePostal.value,profileDistrict.value.trim());
        scheduleProfilePostalLookup();editor.showModal();
    }));
    birth.addEventListener('input', () => birth.setCustomValidity(''));
    form.querySelectorAll('input:not([type="date"])').forEach(input => input.addEventListener('input', () => input.setCustomValidity('')));
    function validateProfile() {
        form.querySelectorAll('input:not([type="date"])').forEach(input => {
            input.setCustomValidity(input.required&&!input.readOnly&&!input.value.trim()?'This field is required.':'');
        });
        const cutoff = latestAdultBirthDate();
        const born = new Date(`${birth.value}T00:00:00`);
        birth.setCustomValidity(born > cutoff ? 'You must be at least 18 years old.' : '');
        return form.reportValidity();
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if(!validateProfile())return;
        if(profilePostal.value!==profilePostalCode)scheduleProfilePostalLookup();
        const request=profilePostalRequest,save=form.querySelector('[type="submit"]');
        save.disabled=true;
        try {
            if(profilePostalTimer)startProfilePostalLookup();
            if(profilePostalPending)await profilePostalPending;
            if(!editor.open||request!==profilePostalRequest||!validateProfile())return;
        const payload={...Object.fromEntries(new FormData(form)),...profileExtraData(form)};
        const result=await profileRequest('update',payload);
        courierUser={...courierUser,...result.profile};
        document.querySelectorAll('[data-value="iban"]').forEach(node=>node.textContent=courierUser.iban||'');
        form.querySelectorAll('input:not([data-profile-extra])').forEach(input => {
            document.querySelector(`[data-value="${input.name}"]`).textContent = input.name === 'birth' ? input.value.split('-').reverse().join('-') : input.value.trim();
        });
        const name = form.elements.namedItem('name').value.trim();
        document.querySelectorAll('[data-name]').forEach(node => { node.textContent = name; });
        const firstName = document.querySelector('[data-first-name]');
        if (firstName) firstName.textContent = `${name.split(/\s+/)[0]}.`;
        document.querySelectorAll('[data-initials]').forEach(node => { node.textContent = name.split(/\s+/).map(part => part[0]).slice(0, 2).join('').toUpperCase(); });
        editor.close(); document.getElementById('profile-feedback').textContent = 'Profile saved to the database.';
        window.dispatchEvent(new CustomEvent('cms:notification',{detail:{type:'profile',title:'Profile updated',message:'Your profile changes were applied.',target:'profile'}}));
        } catch(error){editFeedback.textContent=error.message;} finally {save.disabled=false;}
    });
    document.getElementById('profile-photo').addEventListener('change', async event => {
        const file = event.target.files[0]; if (!file) return;
        const feedback = document.getElementById('photo-feedback');
        const error = fileMessage(event.target);
        if (error) {
            feedback.textContent = error; event.target.value = ''; return;
        }
        feedback.textContent='Saving photo...';
        const body=new FormData();body.append('photo',file);
        try{const response=await fetch('backend/api/profile.php?action=photo',{method:'POST',body}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not save your photo.');courierUser={...courierUser,...data.profile};paintCourierPhoto();feedback.textContent='Photo saved to the database.';}catch(error){feedback.textContent=error.message;}

    });
    }
    setupVehicleForm(document.getElementById('vehicle-registration-form'));
})();

(() => {
    'use strict';
    const key = `cms.courier.${courierUser.courier_id}.delivery-state.v2`;
    // WP1: a lista de encomendas disponíveis vem do servidor (só encomendas pagas). Chave nova para não reaproveitar os exemplos antigos.
    const catalogKey = `cms.courier.${courierUser.courier_id}.available-orders.v1`;
    const orderStatuses = new Map([
        ['initiated', 'Initiated'], ['picked_up', 'Picked up'],
        ['in_transit', 'In transit'], ['delivery_day', 'Delivery day'],
        ['completed', 'Completed'], ['cancelled', 'Cancelled']
    ]);
    const cancellationReasons = new Map([
        ['customer_request', 'Customer requested cancellation'],
        ['customer_unavailable', 'Unable to contact or reach the customer'],
        ['pickup_unavailable', 'Pickup unavailable or parcel not ready'],
        ['incorrect_address', 'Incorrect or inaccessible delivery address'],
        ['vehicle_issue', 'Vehicle breakdown or accident'],
        ['unsafe_conditions', 'Unsafe delivery conditions'],
        ['personal_emergency', 'Personal emergency'],
        ['other', 'Other']
    ]);
    const $ = id => document.getElementById(id);
    const notify=detail=>window.dispatchEvent(new CustomEvent('cms:notification',{detail}));
    // Orders survive page navigation within this tab, just like work mode and availability.
    const memory = new Map();
    function read(name) {
        if(memory.has(name))return memory.get(name);
        try {
            const value=JSON.parse(sessionStorage.getItem(name)||'null');
            if(value!==null)memory.set(name,value);
            return value;
        } catch {return null;}
    }
    function write(name, value) {
        memory.set(name, value);
        try {sessionStorage.setItem(name,JSON.stringify(value));} catch {}
    }
    const testRunId=Date.now().toString(36).slice(-5).toUpperCase()+Math.random().toString(36).slice(2,4).toUpperCase();
    const validProposal = o => o && ['client', 'origin', 'destination', 'pickup', 'dropoff', 'date', 'vehicle', 'cargo'].every(k => typeof o[k] === 'string');
    const valid = o => validProposal(o) && typeof o.id === 'string';
    let acceptedOrderNumber = 0;
    const hours=value=>value*60*60*1000;
    const localDateKey=date=>`${date.getFullYear()}-${String(date.getMonth()+1).padStart(2,'0')}-${String(date.getDate()).padStart(2,'0')}`;
    const serviceType=order=>order.serviceType==='express'?'express':'standard';
    const serviceName=order=>serviceType(order)==='express'?'Express':'Standard';
    const dateTime=value=>{
        if(!value)return 'To be arranged';
        const date=new Date(value);
        return Number.isNaN(date.getTime())?'Not scheduled':new Intl.DateTimeFormat('en-GB',{weekday:'short',day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}).format(date);
    };
    function serviceBadge(order) {return el('span',`service-badge service-${serviceType(order)}`,serviceName(order));}
    function timingText(order) {return `${'Scheduled pickup'}: ${dateTime(order.pickupAt)} | ${serviceType(order)==='express'?'Deliver by':'Deliver no earlier than'}: ${dateTime(order.expectedDeliveryAt)}`;}
    // Work preference and availability are restored from SQL; the browser copy is only a cache.
    const courierSessionKey=`cms.courier.${courierUser.courier_id}.session.v1`;
    let workPreference=null, preferenceReady=false, preferenceLoading=false;
    let preferencePeriod=null;
    const currentPeriod=()=>new Intl.DateTimeFormat('en-GB',{timeZone:'Europe/Lisbon',year:'numeric',month:'2-digit'}).format(new Date());
    async function loadWorkPreference() {
        if(preferenceLoading)return;preferenceLoading=true;
        try {
            const response=await fetch('backend/api/work_preference.php',{cache:'no-store'}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not load work preference.');
            workPreference=data.preference?.regime_type||null;preferenceReady=true;preferencePeriod=currentPeriod();
            const availabilityResponse=await fetch('backend/api/fleet.php?action=availability',{cache:'no-store'}),availabilityData=await availabilityResponse.json();
            if(!availabilityResponse.ok||!availabilityData.ok)throw Error(availabilityData.error||'Could not load availability.');
            available.checked=!!workPreference&&availabilityData.available;
            if(workPreference&&pendingAvailability){pendingAvailability=false;await goAvailable();}
            saveCourierSession();
            if(workPreference&&workModeDialog.open)workModeDialog.close();
            render();maybePromptWorkMode();notifyNewOffers();
        } catch(error) {feedback.textContent=error.message;}
        finally {preferenceLoading=false;}
    }
    let pendingAvailability=false;
    const workModeDialog=$('work-mode-dialog');
    const currentWorkMode=()=>workPreference;
    function renderWorkMode() {
        const mode=currentWorkMode();
        const badge=$('work-mode-badge');badge.className=`service-badge${mode?' service-'+mode:''}`;
        badge.textContent=mode?mode==='express'?'Express':'Standard':'Selection required';
        $('work-mode-description').textContent=mode==='express'?'Express: scheduled pickup, including future bookings.':mode==='standard'?'Standard: delivery no earlier than 48 hours after payment, or the later time requested by the client.':'Choose Express or Standard before accepting new orders.';
        $('choose-work-mode').hidden=!!mode;
    }
    function openWorkMode() {
        if(!preferenceReady||currentWorkMode())return;
        if(document.querySelector('dialog[open]'))return;
        $('work-mode-form').reset();$('work-mode-feedback').textContent='';workModeDialog.showModal();
    }
    function maybePromptWorkMode() {
        if(preferencePeriod!==currentPeriod()){preferenceReady=false;workPreference=null;available.checked=false;render();loadWorkPreference();return;}
        if(preferenceReady&&!currentWorkMode()&&!document.hidden)openWorkMode();
    }
    $('choose-work-mode').addEventListener('click',openWorkMode);
    $('work-mode-form').addEventListener('submit',async event=>{
        event.preventDefault();
        if(currentWorkMode())return;
        const mode=$('work-mode-form').querySelector('input[name="work_mode"]:checked')?.value;
        if(!['express','standard'].includes(mode)){$('work-mode-feedback').textContent='Choose Express or Standard.';return;}
        const submit=$('work-mode-form').querySelector('[type="submit"]');
        if(submit.disabled)return;submit.disabled=true;
        try {
            const response=await fetch('backend/api/work_preference.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({regime_type:mode})}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not save work preference.');
            workPreference=data.preference.regime_type;preferenceReady=true;preferencePeriod=currentPeriod();saveCourierSession();
            const resumeAvailability=pendingAvailability;pendingAvailability=false;
            workModeDialog.close();render();
            if(resumeAvailability)goAvailable();
        } catch(error){$('work-mode-feedback').textContent=error.message;}
        finally{submit.disabled=false;}
    });
    workModeDialog.addEventListener('cancel',event=>{if(!currentWorkMode())event.preventDefault();});
    workModeDialog.addEventListener('close',()=>{if(!currentWorkMode())pendingAvailability=false;});
    function orderEligibilityReason(order) {
        const mode=currentWorkMode();
        if(!mode)return 'Choose your work mode before accepting orders.';
        if(!['express','standard'].includes(order.serviceType))return 'This offer has no valid service type.';
        if(order.serviceType!==mode)return `Your work mode is ${mode==='express'?'Express':'Standard'}. Only matching orders can be accepted.`;
        const delivery=new Date(order.expectedDeliveryAt).getTime(),now=Date.now();
        if(!order.expectedDeliveryAt||!Number.isFinite(delivery))return 'A valid expected delivery time is required.';

        if(order.serviceType==='express'&&delivery<=now)return 'The Express delivery deadline has already passed.';
        return '';
    }
    function weekStart(date) {const result=new Date(date);result.setHours(0,0,0,0);result.setDate(result.getDate()-((result.getDay()+6)%7));return result;}
    function deliveryCompletionReason(order) {
        const earliest = new Date(order.expectedDeliveryAt).getTime();
        if(serviceType(order)==='standard'&&(!order.expectedDeliveryAt||!Number.isFinite(earliest)))return 'A valid expected delivery time is required.';
        return serviceType(order)==='standard' && Number.isFinite(earliest) && Date.now()<earliest
            ? `Standard delivery cannot be completed before ${dateTime(order.expectedDeliveryAt)}.` : '';
    }
    function addDays(date,days) {const result=new Date(date);result.setDate(result.getDate()+days);return result;}
    let scheduleWeek=weekStart(new Date());
    const scheduleColors=new Map();
    function scheduleColor(id) {
        if(!scheduleColors.has(id))scheduleColors.set(id,Math.round(scheduleColors.size*137.508)%360);
        return scheduleColors.get(id);
    }
    function scheduleDeliveryDate(order) {
        const expected=new Date(order.expectedDeliveryAt);
        if(serviceType(order)!=='standard')return expected;
        // Calendar planning only: do not modify the order's payment-based delivery window.
        const pickup=new Date(order.pickupAt).getTime();
        if(!Number.isFinite(pickup))return expected;
        const earliest=pickup+48*60*60*1000;
        return new Date(Math.max(earliest,Number.isFinite(expected.getTime())?expected.getTime():earliest));
    }
    function renderSchedule(s) {
        const start=new Date(scheduleWeek),end=addDays(start,7),filter=$('schedule-filter').value;
        $('schedule-week-label').textContent=`${start.toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'})} - ${addDays(end,-1).toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'})}`;
        const records=s.activeOrders.filter(item=>item.order.scheduleEligible!==false&&!['completed','delivered','cancelled','returned'].includes(item.phase)&&!['completed','delivered','cancelled','returned'].includes(item.order.orderStatus)).map(item=>({order:item.order,status:orderStatuses.get(item.phase)}));
        const events=[],seen=new Set();
        for(const item of records) {
            if(seen.has(item.order.id))continue;seen.add(item.order.id);
            if(filter!=='all'&&serviceType(item.order)!==filter)continue;
            for(const [kind,value]of [['Pickup',item.order.pickupAt],[serviceType(item.order)==='express'?'Deliver by':'Planned delivery',item.order.expectedDeliveryAt]]) {
                const date=kind==='Pickup'?new Date(value):scheduleDeliveryDate(item.order);
                if(date>=start&&date<end)events.push({item,kind,date});
            }
        }
        events.sort((a,b)=>a.date-b.date||a.item.order.id.localeCompare(b.item.order.id));
        const fragment=document.createDocumentFragment();
        for(let index=0;index<7;index++) {
            const day=addDays(start,index),dateKey=localDateKey(day),section=el('section','schedule-day'),heading=el('h3','',day.toLocaleDateString('en-GB',{weekday:'short',day:'numeric',month:'short'}));
            section.dataset.date=dateKey;
            if(dateKey===localDateKey(new Date())){section.classList.add('is-today');heading.append(el('small','','Today'));}
            const content=el('div','schedule-events'),dayEvents=events.filter(event=>localDateKey(event.date)===dateKey);
            if(!dayEvents.length)content.append(el('p','schedule-day-empty','No stops scheduled'));
            for(const event of dayEvents) {
                const {order}=event.item,hue=scheduleColor(order.id),button=el('button','schedule-event'),time=el('time','',event.date.toLocaleTimeString('en-GB',{hour:'2-digit',minute:'2-digit'}));
                button.type='button';button.dataset.orderId=order.id;button.dataset.eventKind=event.kind;
                button.style.setProperty('--event-color',`hsl(${hue} 60% 35%)`);button.style.setProperty('--event-fill',`hsl(${hue} 60% 94%)`);
                time.dateTime=event.date.toISOString();
                button.setAttribute('aria-label',`${event.kind}, ${dateTime(event.date)}, ${order.id}, ${serviceName(order)}, ${order.origin} to ${order.destination}`);
                button.append(serviceBadge(order),time,el('strong','',event.kind));
                if(event.kind!=='Pickup'&&serviceType(order)==='standard'&&Number.isFinite(new Date(order.pickupAt).getTime())) {
                    const minimum=new Date(order.pickupAt).getTime()+48*60*60*1000;
                    button.append(el('span','',`Pickup: ${dateTime(order.pickupAt)}`),el('span','',event.date.getTime()===minimum?'+48 hours after scheduled pickup':'Later scheduled delivery'));
                }
                button.append(el('span','',order.id),el('span','',event.kind==='Pickup'?order.pickup:order.dropoff),el('span','',event.item.status));
                button.addEventListener('click',()=>showOrderDetails(order,event.item.status));content.append(button);
            }
            section.append(heading,content);fragment.append(section);
        }
        $('schedule-grid').replaceChildren(fragment);
        const orderCount=new Set(events.map(event=>event.item.order.id)).size;
        $('schedule-summary').textContent=`${orderCount} order${orderCount===1?'':'s'} / ${events.length} scheduled stop${events.length===1?'':'s'}`;
        $('schedule-empty').hidden=events.length>0;
    }
    for(const [id,offset]of [['schedule-prev',-7],['schedule-next',7]])$(id).addEventListener('click',()=>{scheduleWeek=addDays(scheduleWeek,offset);renderSchedule(state());});
    $('schedule-today').addEventListener('click',()=>{scheduleWeek=weekStart(new Date());renderSchedule(state());});
    $('schedule-filter').addEventListener('change',()=>renderSchedule(state()));
    function catalog() {
        const value = read(catalogKey), seen = new Set();
        return (Array.isArray(value) ? value : []).filter(o => {
            if (!validProposal(o) || typeof o.requestKey !== 'string' || seen.has(o.requestKey)) return false;
            seen.add(o.requestKey); return true;
        });
    }
    function initialState() {
        return {activeOrders:[],selectedOrderId:null,handled:{},history:[]};
    }
    function restoreOrderSession() {
        const saved=read(key);
        if(!saved||!Array.isArray(saved.activeOrders)||!Array.isArray(saved.history)||!saved.handled||typeof saved.handled!=='object') {
            write(key,initialState());
        }
        if(!Array.isArray(read(catalogKey)))write(catalogKey,[]);
    }
    function state() {
        return read(key);
    }
    function selectedOrder(s) {
        return s.activeOrders.find(item=>item.order.id===s.selectedOrderId)||null;
    }
    const available=$('availability-toggle');
    const feedback=$('available-orders-feedback');
    function el(tag, cls, text) {
        const node=document.createElement(tag); if(cls) node.className=cls;
        if(text!==undefined) node.textContent=text; return node;
    }
    function details(order, availableSummary = false, inline = false) {
        const dl=el(inline?'span':'dl','order-details');
        const quantity=(value,unit)=>Number.isFinite(value)?`${new Intl.NumberFormat('pt-PT',{maximumFractionDigits:3}).format(value)} ${unit}`:'\u2014';
        const cargoDetails=[['Weight',quantity(order.weight,'kg')],['Volume',quantity(order.volume,'m\u00b3')],['Earnings',euros(order.earnings)]];
        const entries=availableSummary
            ? [cargoDetails[0],cargoDetails[1],['Origin',order.pickup],['Destination',order.dropoff],cargoDetails[2]]
            : [['Client',order.client],['Pickup',order.pickup],['Destination',order.dropoff],['Delivery Date',order.date],['Vehicle',order.vehicle],['Cargo',order.cargo],...cargoDetails];
        entries.push(['Service',serviceName(order)],['Scheduled pickup',dateTime(order.pickupAt)],[serviceType(order)==='express'?'Deliver by':'Deliver no earlier than',dateTime(order.expectedDeliveryAt)]);
        for(const [title,value] of entries) {
            const div=el(inline?'span':'div');div.dataset.detail=title;
            div.append(el(inline?'span':'dt',inline?'order-detail-label':'',title),el(inline?'span':'dd',inline?'order-detail-value':'',value));
            dl.append(div);
        } return dl;
    }
    function fleetVehicles() {
        return [...document.querySelectorAll('.fleet-vehicle[data-vehicle-id]')].map(card=>({
            id:card.dataset.vehicleId,plate:card.querySelector('.plate').textContent.trim(),
            name:card.querySelector('h3').textContent.trim(),approved:card.dataset.approved==='true',
            maxWeight:Number(card.dataset.maxWeight),maxVolume:Number(card.dataset.maxVolume)
        }));
    }
    const amount=(value,unit)=>Number.isFinite(value)?`${new Intl.NumberFormat('pt-PT',{maximumFractionDigits:3}).format(value)} ${unit}`:'—';
    function vehicleCapacity(vehicle,order,s) {
        const assigned=s.activeOrders.filter(item=>item.order.vehicleId===vehicle.id||(!item.order.vehicleId&&item.order.vehicle.includes(vehicle.plate)));
        const known=assigned.every(item=>Number.isFinite(item.order.weight)&&item.order.weight>=0&&Number.isFinite(item.order.volume)&&item.order.volume>=0);
        const usedWeight=assigned.reduce((sum,item)=>sum+(item.order.weight||0),0);
        const usedVolume=assigned.reduce((sum,item)=>sum+(item.order.volume||0),0);
        const remainingWeight=Math.max(0,vehicle.maxWeight-usedWeight),remainingVolume=Math.max(0,vehicle.maxVolume-usedVolume);
        let reason='';
        if(!vehicle.approved)reason='Waiting for staff approval.';
        else if(!(vehicle.maxWeight>0&&vehicle.maxVolume>0))reason='Vehicle capacity is unavailable.';
        else if(!known)reason='Capacity cannot be verified: an active order has missing cargo data.';
        else if(!Number.isFinite(order.weight)||order.weight<0||!Number.isFinite(order.volume)||order.volume<0)reason='Order weight and volume are required to check capacity.';
        else {
            const errors=[];
            if(order.weight>remainingWeight+1e-8)errors.push(`Weight exceeds available capacity (${amount(remainingWeight,'kg')}).`);
            if(order.volume>remainingVolume+1e-8)errors.push(`Volume exceeds available capacity (${amount(remainingVolume,'m³')}).`);
            reason=errors.join(' ');
        }
        return {eligible:!reason,reason,remainingWeight,remainingVolume,usedWeight,usedVolume};
    }
    let activeVehicleId=null,vehicleSelection=null,selectingOrder=null,acceptingOrder=null,orderAccepting=false;
    const vehicleDialog=$('order-vehicle-dialog'),acceptDialog=$('order-accept-dialog');
    const activeVehicle=()=>fleetVehicles().find(vehicle=>vehicle.id===activeVehicleId)||null;
    const isAvailable=()=>Boolean(available.checked&&currentWorkMode());
    function saveCourierSession() {
        try {
            sessionStorage.setItem(courierSessionKey,JSON.stringify({mode:workPreference,available:isAvailable()}));
        } catch {}
    }
    async function goAvailable() {
        if(!currentWorkMode()){available.checked=false;pendingAvailability=true;render();openWorkMode();return;}
        available.checked=false;available.disabled=true;
        try{await persistAvailability(true);available.checked=true;saveCourierSession();render();notifyNewOffers();}
        catch(error){feedback.textContent=error.message;available.checked=false;render();}
        finally{available.disabled=false;}
    }
    function renderVehicleChoices() {
        const s=state(),vehicles=fleetVehicles(),fragment=document.createDocumentFragment();
        for(const vehicle of vehicles) {
            const capacity=vehicleCapacity(vehicle,selectingOrder,s),label=el('label','vehicle-picker-option');
            if(!capacity.eligible)label.classList.add('vehicle-picker-unavailable');
            const radio=el('input');radio.type='radio';radio.name='order_vehicle';radio.value=vehicle.id;radio.disabled=!capacity.eligible;
            radio.checked=vehicleSelection===vehicle.id&&capacity.eligible;
            radio.addEventListener('change',()=>{vehicleSelection=vehicle.id;$('order-vehicle-confirm').disabled=false;});
            const info=el('span','vehicle-picker-info');
            info.append(el('strong','',`${vehicle.name} \u00b7 ${vehicle.plate}`),el('span','',`Maximum: ${amount(vehicle.maxWeight,'kg')} / ${amount(vehicle.maxVolume,'m\u00b3')}`),el('span','',`Remaining: ${amount(capacity.remainingWeight,'kg')} / ${amount(capacity.remainingVolume,'m\u00b3')}`));
            if(capacity.reason)info.append(el('span','vehicle-capacity-error',capacity.reason));
            label.append(radio,info);fragment.append(label);
        }
        $('order-vehicle-options').replaceChildren(fragment);
        const selected=vehicles.find(vehicle=>vehicle.id===vehicleSelection);
        const eligible=selected&&vehicleCapacity(selected,selectingOrder,s).eligible;
        if(!eligible)vehicleSelection=null;
        $('order-vehicle-confirm').disabled=!eligible;
    }
    function openVehiclePicker(order) {
        if(!isAvailable())return;
        selectingOrder=order;activeVehicleId=null;vehicleSelection=null;
        $('order-vehicle-summary').textContent=`Choose a vehicle for ${order.origin} \u2192 ${order.destination}.`;
        $('order-vehicle-feedback').textContent='';render();renderVehicleChoices();
        if(!fleetVehicles().some(vehicle=>vehicleCapacity(vehicle,order,state()).eligible))$('order-vehicle-feedback').textContent='No approved vehicle has enough remaining capacity for this order.';
        if(!vehicleDialog.open)vehicleDialog.showModal();
    }
    vehicleDialog.addEventListener('close',()=>{vehicleSelection=null;selectingOrder=null;render();});
    $('order-vehicle-form').addEventListener('submit',event=>{
        event.preventDefault();
        if(!isAvailable()||!selectingOrder){vehicleDialog.close();return;}
        const selected=fleetVehicles().find(vehicle=>vehicle.id===vehicleSelection);
        if(!selected||!vehicleCapacity(selected,selectingOrder,state()).eligible){$('order-vehicle-feedback').textContent='Choose an eligible approved vehicle.';renderVehicleChoices();return;}
        const order=selectingOrder;
        activeVehicleId=selected.id;vehicleDialog.close();openOrderConfirmation(order);
    });
    function renderAcceptance() {
        if(!acceptingOrder)return;
        const vehicle=activeVehicle(),s=state();
        const current=catalog().find(order=>order.requestKey===acceptingOrder.requestKey&&!s.handled[order.requestKey]);
        if(!isAvailable()||!vehicle){acceptDialog.close();return;}
        const capacity=vehicleCapacity(vehicle,current||acceptingOrder,s);
        $('order-accept-summary').textContent=`${serviceName(acceptingOrder)} | ${acceptingOrder.origin} \u2192 ${acceptingOrder.destination} | ${timingText(acceptingOrder)}`;
        $('order-accept-vehicle').textContent=`${vehicle.name} \u00b7 ${vehicle.plate}`;
        $('order-accept-cargo').textContent=`Order: ${amount(acceptingOrder.weight,'kg')} / ${amount(acceptingOrder.volume,'m\u00b3')}`;
        $('order-accept-weight').textContent=amount(capacity.remainingWeight,'kg');
        $('order-accept-volume').textContent=amount(capacity.remainingVolume,'m\u00b3');
        $('order-accept-weight-after').textContent=capacity.eligible?amount(Math.max(0,capacity.remainingWeight-acceptingOrder.weight),'kg'):'\u2014';
        $('order-accept-volume-after').textContent=capacity.eligible?amount(Math.max(0,capacity.remainingVolume-acceptingOrder.volume),'m\u00b3'):'\u2014';
        $('order-accept-feedback').textContent=!current?'This offer is no longer available.':orderEligibilityReason(current)||capacity.reason;
        $('order-accept-confirm').disabled=orderAccepting||!current||!!orderEligibilityReason(current)||!capacity.eligible;
    }
    function openOrderConfirmation(order) {
        if(!isAvailable()){feedback.textContent='Go available before accepting an order.';return;}
        const reason=orderEligibilityReason(order);
        if(reason){feedback.textContent=reason;if(!currentWorkMode())openWorkMode();return;}
        acceptingOrder=order;renderAcceptance();
        if(!acceptDialog.open)acceptDialog.showModal();
    }
    acceptDialog.addEventListener('close',()=>{acceptingOrder=null;activeVehicleId=null;});
    $('order-accept-form').addEventListener('submit',async event=>{
        event.preventDefault();if(orderAccepting||!acceptingOrder||!isAvailable())return;
        const order=acceptingOrder,vehicleId=activeVehicleId;
        orderAccepting=true;$('order-accept-confirm').disabled=true;
        try {if(await change('accept',order,null,vehicleId))acceptDialog.close();}
        catch {$('order-accept-feedback').textContent='Could not accept this order. Please try again.';}
        finally {orderAccepting=false;if(acceptDialog.open)renderAcceptance();}
    });
    // Recusar uma proposta não se pode desfazer: o estafeta tem de confirmar primeiro.
    const rejectDialog=$('order-reject-dialog');
    let rejectingOrder=null,orderRejecting=false;
    function openRejectConfirmation(order) {
        rejectingOrder=order;
        $('order-reject-summary').textContent=`${serviceName(order)} | ${order.origin} \u2192 ${order.destination} | ${timingText(order)}`;
        $('order-reject-feedback').textContent='';$('order-reject-confirm').disabled=false;
        if(!rejectDialog.open)rejectDialog.showModal();
    }
    rejectDialog.addEventListener('cancel',event=>{if(orderRejecting)event.preventDefault();});
    rejectDialog.addEventListener('close',()=>{rejectingOrder=null;});
    $('order-reject-form').addEventListener('submit',async event=>{
        event.preventDefault();if(orderRejecting||!rejectingOrder)return;
        const order=rejectingOrder;
        orderRejecting=true;$('order-reject-confirm').disabled=true;
        try {
            if(await change('reject',order)) {
                rejectDialog.close();
                notify({type:'order',title:'Order rejected',message:`${order.origin} \u2192 ${order.destination} was removed from your available orders.`,target:'home'});
            } else $('order-reject-feedback').textContent='This order has already been handled.';
        } catch {$('order-reject-feedback').textContent='Could not reject this order. Please try again.';}
        finally {orderRejecting=false;if(rejectDialog.open)$('order-reject-confirm').disabled=false;}
    });
    async function syncDispatchLocation() {
        // Reuse an existing geolocation grant without introducing a permission prompt.
        if(!navigator.geolocation||!navigator.permissions)return;
        try{
            const permission=await navigator.permissions.query({name:'geolocation'});if(permission.state!=='granted')return;
            const position=await new Promise((resolve,reject)=>navigator.geolocation.getCurrentPosition(resolve,reject,{maximumAge:60000,timeout:2500}));
            await fetch('backend/api/dispatch.php?action=location',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({lat:position.coords.latitude,lng:position.coords.longitude})});
        }catch{} // Keep the last confirmed drop-off / configured base as fallback.
    }
    async function persistAvailability(value) {
        if(value)await syncDispatchLocation();
        const response=await fetch('backend/api/fleet.php?action=availability',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({available:value})}),data=await response.json();
        if(!response.ok||!data.ok)throw Error(data.error||'Could not save availability.');
    }
    async function goOffline() {
        available.checked=false;activeVehicleId=null;vehicleSelection=null;
        saveCourierSession();
        if(vehicleDialog.open)vehicleDialog.close();
        if(acceptDialog.open)acceptDialog.close();
        if(rejectDialog.open)rejectDialog.close();
        render();available.disabled=true;
        try{await persistAvailability(false);}
        catch(error){available.checked=!!currentWorkMode();saveCourierSession();render();feedback.textContent=error.message;}
        finally{available.disabled=false;}
    }

    const podRecords = new Map();
    async function podRecord(orderId, record) {
        if(record){podRecords.set(orderId,record);return record;}
        if(podRecords.has(orderId))return podRecords.get(orderId);
        const id=Number(String(orderId).replace('ORD-','')),response=await fetch('backend/api/orders.php?action=pod&order_id='+id,{cache:'no-store'}),data=await response.json();
        if(!response.ok||!data.ok)throw Error(data.error||'Could not load the POD.');if(!data.pod)return null;
        const image=async url=>{if(!url)return null;const result=await fetch(url,{cache:'no-store'});if(!result.ok)throw Error('Could not load the POD image.');return result.blob();};
        const [photo,signature]=await Promise.all([image(data.pod.photo_url),image(data.pod.signature_url)]);
        record={orderId,photo,signature,savedAt:data.pod.submitted_at.replace(' ','T'),client:'',pickupPoint:data.pod.pickup_point_name?{name:data.pod.pickup_point_name,reason:data.pod.pickup_point_reason}:null};podRecords.set(orderId,record);return record;
    }
    const podDialog=$('pod-submit-dialog'),podCanvas=$('pod-signature'),podContext=podCanvas.getContext('2d');
    let podTarget=null,podPickupPoint=false,podSaving=false,podInk=false,podPointer=null,podPhotoURL,podSignatureURL;
    let podViewURLs=[],podViewVersion=0;
    const imageError=file=>!file?'Choose an image.':!['image/jpeg','image/png','image/webp'].includes(file.type)?'Use a JPG, PNG or WebP image.':file.size>5*1024*1024?'Each image must be 5 MB or smaller.':'';
    function verifyPodImage(blob) {
        return new Promise((resolve,reject)=>{
            const image=new Image(),url=URL.createObjectURL(blob);
            image.onload=()=>{URL.revokeObjectURL(url);resolve();};
            image.onerror=()=>{URL.revokeObjectURL(url);reject(new Error('One of the images could not be opened. Choose a valid photo or signature image.'));};
            image.src=url;
        });
    }
    function releasePodPreviews() {
        if(podPhotoURL)URL.revokeObjectURL(podPhotoURL);
        if(podSignatureURL)URL.revokeObjectURL(podSignatureURL);
        podPhotoURL=podSignatureURL=null;
    }
    function clearPodSignature() {
        podContext?.clearRect(0,0,podCanvas.width,podCanvas.height);
        podInk=false;podPointer=null;$('pod-signature-file').value='';
        $('pod-signature-preview').hidden=true;$('pod-signature-preview').removeAttribute('src');
        if(podSignatureURL)URL.revokeObjectURL(podSignatureURL);podSignatureURL=null;
    }
    function canSubmitPod(order) {
        return state().activeOrders.some(item=>item.order.id===order.id) && !podRecords.has(order.id);
    }
    function openPodSubmission(order,pickupPoint=false) {
        if(podSaving || !canSubmitPod(order))return;
        const timingError=deliveryCompletionReason(order);
        if(timingError){feedback.textContent=timingError;$('order-status-error').textContent=timingError;return;}
        podTarget=order;podPickupPoint=pickupPoint;$('pod-submit-form').reset();releasePodPreviews();clearPodSignature();
        $('pod-pickup-fields').hidden=!pickupPoint;$('pod-pickup-fields').disabled=!pickupPoint;
        // Both completion types require the recipient delivery code when one is assigned.
        let codeField=$('pod-delivery-code');
        if(!codeField){
            const group=el('div','form-group pod-code-group'),label=el('label','','Recipient delivery code *');
            codeField=el('input');codeField.id='pod-delivery-code';codeField.inputMode='numeric';codeField.maxLength=6;codeField.autocomplete='off';codeField.placeholder='000000';label.htmlFor=codeField.id;
            group.append(label,codeField,el('p','pod-hint','Ask the recipient for the 6-digit code they received when you accepted the order.'));
            $('pod-submit-feedback').before(group);
        }
        codeField.value='';codeField.required=Boolean(order.hasDeliveryCode);codeField.pattern='[0-9]{6}';codeField.closest('.pod-code-group').hidden=!order.hasDeliveryCode;
        $('pod-submit-title').textContent=pickupPoint?'Pickup point delivery':'Proof of delivery';
        $('pod-introduction').textContent=pickupPoint?'Enter the reason and pickup point name, then add an order photo or the signature of the person responsible for the pickup point. At least one is required; you can provide both.':"Add a delivery photo or the client's signature to complete this order. At least one is required; you can provide both.";
        $('pod-photo-title').textContent=pickupPoint?'Order photo':'Delivery photo';
        $('pod-signature-title').textContent=pickupPoint?'Pickup point representative signature':'Client signature';
        $('pod-signature-instructions').textContent=pickupPoint?'Ask the person responsible for the pickup point to sign below, or upload their signature.':"Draw the client's signature below, or upload a signature image.";
        podCanvas.setAttribute('aria-label',pickupPoint?'Pickup point representative signature drawing area':'Client signature drawing area');
        $('pod-photo-preview').hidden=true;$('pod-photo-preview').removeAttribute('src');
        $('pod-submit-order').textContent=order.id;
        $('pod-client-name').textContent=pickupPoint?'Signature of the person responsible for the pickup point.':`Client: ${order.client}`;
        $('pod-submit-feedback').textContent='';
        $('pod-save').textContent=pickupPoint?'Complete at pickup point':'Save POD & complete order';
        $('order-details-dialog').close();
        if(!podDialog.open)podDialog.showModal();
    }
    $('pod-photo').addEventListener('change',()=>{
        const file=$('pod-photo').files[0];
        $('pod-submit-feedback').textContent=file?imageError(file):'';
        if(podPhotoURL)URL.revokeObjectURL(podPhotoURL);podPhotoURL=null;
        $('pod-photo-preview').hidden=true;
        if(file&&!imageError(file)){podPhotoURL=URL.createObjectURL(file);$('pod-photo-preview').src=podPhotoURL;$('pod-photo-preview').hidden=false;}
    });
    $('pod-signature-file').addEventListener('change',()=>{
        const file=$('pod-signature-file').files[0];
        $('pod-submit-feedback').textContent=file?imageError(file):'';
        if(podSignatureURL)URL.revokeObjectURL(podSignatureURL);podSignatureURL=null;
        $('pod-signature-preview').hidden=true;
        if(file&&!imageError(file)){
            podContext?.clearRect(0,0,podCanvas.width,podCanvas.height);podInk=false;
            podSignatureURL=URL.createObjectURL(file);$('pod-signature-preview').src=podSignatureURL;$('pod-signature-preview').hidden=false;
        }
    });
    $('pod-clear-signature').addEventListener('click',clearPodSignature);
    function signaturePoint(event) {
        const rect=podCanvas.getBoundingClientRect();
        return [(event.clientX-rect.left)*podCanvas.width/rect.width,(event.clientY-rect.top)*podCanvas.height/rect.height];
    }
    podCanvas.addEventListener('pointerdown',event=>{
        if(podSaving||!podContext||!event.isPrimary||event.button!==0)return;
        event.preventDefault();
        if($('pod-signature-file').files.length)clearPodSignature();
        podPointer=event.pointerId;podCanvas.setPointerCapture(event.pointerId);
        const [x,y]=signaturePoint(event);podContext.strokeStyle='#10291a';podContext.fillStyle='#10291a';
        podContext.lineWidth=4;podContext.lineCap='round';podContext.lineJoin='round';
        podContext.beginPath();podContext.arc(x,y,2,0,Math.PI*2);podContext.fill();
        podContext.beginPath();podContext.moveTo(x,y);podInk=true;
    });
    podCanvas.addEventListener('pointermove',event=>{
        if(podPointer!==event.pointerId||podSaving)return;
        const [x,y]=signaturePoint(event);podContext.lineTo(x,y);podContext.stroke();
    });
    for(const type of ['pointerup','pointercancel','lostpointercapture'])podCanvas.addEventListener(type,()=>{podPointer=null;});
    podDialog.addEventListener('cancel',event=>{if(podSaving)event.preventDefault();});
    podDialog.addEventListener('close',()=>{releasePodPreviews();podTarget=null;});
    $('pod-submit-form').addEventListener('submit',async event=>{
        event.preventDefault();if(podSaving||!podTarget)return;
        const order=podTarget;
        if(!canSubmitPod(order)) { $('pod-submit-feedback').textContent='POD submission is only available when completing an active order.';return; }
        const timingError=deliveryCompletionReason(order);
        if(timingError){$('pod-submit-feedback').textContent=timingError;return;}
        const photo=$('pod-photo').files[0],signatureFile=$('pod-signature-file').files[0];
        const pickupPoint=podPickupPoint?{reason:$('pod-pickup-reason').value.trim(),name:$('pod-pickup-name').value.trim()}:null;
        const pickupError=pickupPoint&&(!pickupPoint.reason||pickupPoint.reason.length>1000)?'Enter the reason for delivery to the pickup point (up to 1,000 characters).':pickupPoint&&(!pickupPoint.name||pickupPoint.name.length>160)?'Enter the pickup point name (up to 160 characters).':'';
        const error=pickupError||(!photo&&!signatureFile&&!podInk?'Add a delivery photo or a signature to complete this order.':'')
            ||(photo?imageError(photo):'')||(signatureFile?imageError(signatureFile):'');
        const deliveryCode=order.hasDeliveryCode?$('pod-delivery-code').value.trim():'';
        if(!error&&order.hasDeliveryCode&&!/^[0-9]{6}$/.test(deliveryCode)){$('pod-submit-feedback').textContent='Enter the 6-digit delivery code given by the recipient.';return;}
        if(error){$('pod-submit-feedback').textContent=error;return;}
        podSaving=true;
        const controls=[...podDialog.querySelectorAll('button,input,textarea')];controls.forEach(control=>{control.disabled=true;});
        $('pod-submit-feedback').textContent='Completing order…';
        try {
            const signature=signatureFile||(podInk?await new Promise((resolve,reject)=>podCanvas.toBlob(blob=>blob?resolve(blob):reject(new Error('Could not capture the signature. Please try again.')),'image/png')):null);
            await Promise.all([photo,signature].filter(Boolean).map(verifyPodImage));
            if(!canSubmitPod(order))throw new Error('This order is no longer available for POD submission.');
            const savedAt=new Date().toISOString();
            await podRecord(order.id,{orderId:order.id,photo,signature,client:order.client,savedAt});
            const metadata={savedAt,client:order.client,deliveryCode,...(pickupPoint?{pickupPoint}:{})};
            if(!await change('completed',order,metadata)) {
                podRecords.delete(order.id);
                throw new Error(lastChangeError||'The order is no longer active. Reopen its details to check the POD.');
            }
            podDialog.close();showOrderDetails(order,'Completed');
        } catch(error){$('pod-submit-feedback').textContent=error.message||'Could not save the POD. Please try again.';}
        finally {podSaving=false;controls.forEach(control=>{control.disabled=false;});}
    });
    function releasePodView() {podViewVersion++;podViewURLs.forEach(url=>URL.revokeObjectURL(url));podViewURLs=[];}
    $('order-details-dialog').addEventListener('close',releasePodView);
    async function renderPod(order,container) {
        const version=podViewVersion;
        const section=el('section','pod-record');section.append(el('h3','','Proof of delivery'));
        const loading=el('p','pod-hint','Loading POD…');section.append(loading);container.append(section);
        try {
            const record=await podRecord(order.id);
            if(version!==podViewVersion)return;
            loading.remove();
            if(!record?.photo&&!record?.signature){
                section.append(el('p','pod-hint','No POD is stored for this order.'));
                return;
            }
            const parts=el('div','pod-parts');
            for(const [title,blob] of [['Delivery photo',record.photo],[order.pickupPoint?'Pickup point representative signature':'Client signature',record.signature]]) {
                if(!blob)continue;
                const part=el('section','pod-part'),url=URL.createObjectURL(blob);podViewURLs.push(url);
                const image=el('img','pod-preview');image.src=url;image.alt=`${title} for order ${order.id}`;
                const link=el('a','','Open full image');link.href=url;link.target='_blank';link.rel='noopener';
                part.append(el('h3','',title),image,link);parts.append(part);
            }
            section.append(parts,el('p','pod-hint',`${order.pickupPoint?'Pickup point: '+order.pickupPoint.name:'Client: '+record.client} · Saved: ${new Date(record.savedAt).toLocaleString()}`));
        } catch(error){if(version===podViewVersion)loading.textContent=error.message;}
    }

    let lastChangeError='';
    async function change(action,order,pod = null,vehicleId = null,cancellation = null) {
        lastChangeError='';

        if(action==='accept'&&!vehicleId) {
            if(!isAvailable()){feedback.textContent='Go available before accepting an order.';return false;}
            const reason=orderEligibilityReason(order);
            if(reason){feedback.textContent=reason;return false;}
            openVehiclePicker(order);return false;
        }
        if(action==='completed') {
            const timingError=deliveryCompletionReason(order);
            if(timingError){feedback.textContent=timingError;$('order-status-error').textContent=timingError;return false;}
            const evidence=podRecords.get(order.id);
            if(!pod||(!evidence?.photo&&!evidence?.signature)) {
                if(evidence&&!evidence.photo&&!evidence.signature)podRecords.delete(order.id);
                const item=state().activeOrders.find(item=>item.order.id===order.id);
                if(item)openPodSubmission(item.order,Boolean(pod?.pickupPoint));
                return false;
            }
        }
        if(action==='cancelled'&&(!cancellationReasons.has(cancellation?.reason)||typeof cancellation?.note!=='string'||cancellation.note.length>1000))return false;
        // WP3: a recusa fica registada no servidor, que passa logo a proposta ao estafeta seguinte mais próximo
        if(action==='reject'&&order.offerId) {
            const response=await fetch('backend/api/dispatch.php?action=decline',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:order.databaseId})}),data=await response.json();
            await loadAvailableOrders();
            if(!response.ok||!data.ok){feedback.textContent=data.error||'Could not decline this proposal.';return false;}
            return true;
        }
        if(order.databaseId&&action!=='reject') {
            const endpoint=action==='accept'?'accept':action==='completed'?'submit_pod':'status';
            let body,options;
            if(action==='completed'){
                const evidence=podRecords.get(order.id);body=new FormData();body.append('order_id',order.databaseId);
                if(evidence.photo)body.append('photo',evidence.photo,evidence.photo.name||'delivery-photo.jpg');
                if(evidence.signature)body.append('signature',evidence.signature,evidence.signature.name||'signature.png');
                if(pod.pickupPoint){body.append('pickup_point_name',pod.pickupPoint.name);body.append('pickup_point_reason',pod.pickupPoint.reason);}
                if(pod.deliveryCode)body.append('delivery_code',pod.deliveryCode);
                options={method:'POST',body};
            }else{body=action==='accept'?{order_id:order.databaseId,vehicle_id:Number(vehicleId)}:{order_id:order.databaseId,status:action};options={method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)};}
            const response=await fetch('backend/api/orders.php?action='+endpoint,options),data=await response.json();
            if(!response.ok||!data.ok){
                const message=data.error||'Could not update this order.';lastChangeError=message;
                feedback.textContent=message;$('order-accept-feedback').textContent=message;$('order-status-error').textContent=message;return false;
            }
            await loadCourierOrders();await loadAvailableOrders();
            notify({type:'order',title:action==='accept'?'Delivery accepted':'Order updated',message:'ORD-'+order.databaseId+' was updated.',target:'orders',orderId:'ORD-'+order.databaseId});
            return true;
        }
        const commit=()=>{
            const s=state();
            if(action==='accept' || action==='reject') {
                if(s.handled[order.requestKey] || !catalog().some(item=>item.requestKey===order.requestKey)) {
                    $('order-accept-feedback').textContent='This order has already been handled.';return false;
                }
                if(action==='accept' && (!isAvailable()||vehicleId!==activeVehicleId)) {
                    feedback.textContent='Set your availability to Available to accept orders.';
                    $('order-accept-feedback').textContent=feedback.textContent;render();return false;
                }
                let assignedVehicle;
                if(action==='accept') {
                    const currentOrder=catalog().find(item=>item.requestKey===order.requestKey);
                    const modeError=currentOrder&&orderEligibilityReason(currentOrder);
                    if(modeError){$('order-accept-feedback').textContent=modeError;renderAcceptance();return false;}
                    assignedVehicle=activeVehicle();
                    const capacity=currentOrder&&assignedVehicle?vehicleCapacity(assignedVehicle,currentOrder,s):null;
                    if(!capacity?.eligible) {
                        $('order-accept-feedback').textContent=capacity?.reason||'This order or vehicle is no longer available.';
                        renderAcceptance();return false;
                    }
                    order=currentOrder;
                }
                s.handled[order.requestKey]=action==='accept'?'accepted':'rejected';
                if(action==='accept'){
                    const {requestKey, ...proposal}=order;
                    order={...proposal,id:`ORD-${testRunId}-${String(++acceptedOrderNumber).padStart(2,'0')}`};
                    s.activeOrders.push({order:{...order,vehicleId:assignedVehicle.id,vehicle:`${assignedVehicle.name} \u00b7 ${assignedVehicle.plate}`,startedAt:new Date().toISOString()},phase:'initiated'});
                    if(!s.selectedOrderId)s.selectedOrderId=order.id;
                }
                feedback.textContent='';
            } else {
                const item=s.activeOrders.find(item=>item.order.id===order.id);
                if(!item || !orderStatuses.has(action) || item.phase===action) return;
                item.phase=action;
                item.order.statusUpdatedAt=new Date().toISOString();
                if(action==='completed'&&pod.pickupPoint)item.order.pickupPoint={...pod.pickupPoint};
                if(action==='completed'||action==='cancelled') {
                    const closedAt=new Date().toISOString();
                    if(action==='cancelled') {
                        item.order.earnings=0;
                        item.order.cancellation={reason:cancellation.reason,reasonLabel:cancellationReasons.get(cancellation.reason),note:cancellation.note.trim(),cancelledAt:closedAt};
                    }
                    s.history.unshift({order:item.order,status:orderStatuses.get(action),...(action==='completed'?{completedAt:closedAt,pod}:{cancelledAt:closedAt})});
                    s.activeOrders=s.activeOrders.filter(active=>active.order.id!==order.id);
                    if(s.selectedOrderId===order.id)s.selectedOrderId=s.activeOrders[0]?.order.id||null;
                }
            }
            write(key,s);render();
            if(action==='accept')notify({type:'order',title:'Delivery accepted',message:`${order.id} is assigned to your selected vehicle.`,target:'orders',orderId:order.id});
            else if(orderStatuses.has(action))notify({type:'status',title:action==='completed'?'Delivery completed':action==='cancelled'?'Delivery cancelled':'Delivery status updated',message:action==='completed'?(pod.pickupPoint?`${order.id}: completed at ${pod.pickupPoint.name}.`:`${order.id}: proof of delivery submitted.`):`${order.id}: ${orderStatuses.get(action)}.`,target:'orders',orderId:order.id});
            return true;
        };
        return commit();
    }
    const euros = value => Number.isFinite(value) ? `€ ${new Intl.NumberFormat('pt-PT',{minimumFractionDigits:2,maximumFractionDigits:2}).format(value)}` : '—';
    const historyDate = item => new Date(item.cancelledAt || item.completedAt || `${item.order.date}T12:00:00`);
    function showOrderDetails(order,status) {
        releasePodView();
        $('order-details-title').textContent=order.id;
        const content=$('order-details-content');
        content.replaceChildren(el('p','order-route',`${order.origin} → ${order.destination}`),details(order),el('p','',`Status: ${order.pickupPoint?'Completed in a pickup point':status}`));
        $('order-details-dialog').showModal();
        if(order.pickupPoint) {
            const section=el('section','order-pickup-details'),data=el('dl','order-details');
            section.append(el('h3','','Pickup point delivery'));
            for(const [label,value]of [['Pickup point',order.pickupPoint.name],['Reason',order.pickupPoint.reason]]) {
                const part=el('div');part.append(el('dt','',label),el('dd','',value));data.append(part);
            }
            section.append(data);content.append(section);
        }
        if(status==='Completed')renderPod(order,content);
        if(status==='Cancelled'&&order.cancellation) {
            const cancellation=order.cancellation,section=el('section','order-cancellation-details');
            section.append(el('h3','','Cancellation details'));
            const data=el('dl','order-details');
            for(const [label,value]of [['Reason',cancellation.reasonLabel],['Additional note',cancellation.note||'No additional note.'],['Cancelled on',new Date(cancellation.cancelledAt).toLocaleString('en-GB')]]) {
                const part=el('div');part.append(el('dt','',label),el('dd','',value));data.append(part);
            }
            section.append(data);content.append(section);
        }
    }
    function renderHistory() {
        const s=state(),unique=new Map();
        for(const item of s.history) if(valid(item.order)) unique.set(item.order.id,item);
        const period=$('orders-period').value;
        const normalize=text=>text.normalize('NFD').replace(/\p{M}/gu,'').toLowerCase();
        const search=normalize($('orders-search').value.trim());
        const cutoff=new Date();cutoff.setHours(0,0,0,0);cutoff.setDate(cutoff.getDate()-Number(period));
        const rows=[...unique.values()].filter(item=>{
            if(period!=='all' && !(historyDate(item)>=cutoff)) return false;
            return normalize(`${item.order.id} ${item.order.client} ${item.order.origin} ${item.order.destination} ${item.status} ${serviceName(item.order)}`).includes(search);
        }).sort((a,b)=>(historyDate(b).getTime()||0)-(historyDate(a).getTime()||0));
        const fragment=document.createDocumentFragment();
        for(const item of rows) {
            const o=item.order,tr=el('tr');
            const date=historyDate(item);
            for(const value of [o.id,o.client,`${o.origin} → ${o.destination}`,Number.isFinite(o.distance)?`${o.distance.toFixed(1)} km`:'—',euros(o.earnings),Number.isNaN(date.getTime())?'—':date.toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'})]) tr.append(el('td','',value));
            const typeBadge=serviceBadge(o);typeBadge.classList.add('history-service-badge');tr.firstElementChild.append(typeBadge);
            if(item.status==='Cancelled')tr.firstElementChild.append(el('span','history-cancelled-badge','Cancelled'));
            if(o.pickupPoint)tr.firstElementChild.append(el('span','history-pickup-badge','Completed in a pickup point'));
            const action=el('td'),button=el('button','history-view','View Details');button.type='button';button.setAttribute('aria-label',`View details for order ${o.id}`);
            button.addEventListener('click',()=>showOrderDetails(o,item.status));action.append(button);tr.append(action);fragment.append(tr);
        }
        $('orders-history-body').replaceChildren(fragment);
        $('orders-history-empty').hidden=rows.length>0;
        $('orders-history-all').hidden=period==='all';
    }
    $('orders-search').addEventListener('input',renderHistory);
    $('orders-period').addEventListener('change',renderHistory);
    $('orders-history-all').addEventListener('click',()=>{
        $('orders-period').value='all';$('orders-search').value='';renderHistory();
        $('history-title').tabIndex=-1;$('history-title').focus({preventScroll:true});
    });
    $('order-client-button').addEventListener('click',()=>{const item=selectedOrder(state());if(item)showOrderDetails(item.order,orderStatuses.get(item.phase));});
    const statusDialog=$('order-status-dialog'),statusForm=$('order-status-form');
    let statusOrderId=null,statusSaving=false;
    function renderStatusChoices(){
    $('order-status-options').replaceChildren();
    const statusChoices=[...orderStatuses];
    statusChoices.splice(statusChoices.findIndex(([value])=>value==='cancelled'),0,['completed_pickup','Completed in a pickup point']);
    for(const [value,label]of statusChoices) {
        const option=el('label','order-status-option'),radio=el('input');
        radio.type='radio';radio.name='order_status';radio.value=value;radio.required=true;
        if(value==='cancelled')option.classList.add('order-status-option-cancel');
        if(value==='completed_pickup')radio.addEventListener('change',()=>{
            const item=state().activeOrders.find(item=>item.order.id===statusOrderId);
            if(item){const timingError=deliveryCompletionReason(item.order);if(timingError){$('order-status-error').textContent=timingError;return;}statusDialog.close();openPodSubmission(item.order,true);}
        });
        option.append(radio,el('span','',value==='cancelled'?'Cancel order':label));$('order-status-options').append(option);
    }
    }
    renderStatusChoices();
    $('open-order-status').addEventListener('click',()=>{
        const item=selectedOrder(state());if(!item)return;
        statusOrderId=item.order.id;
        $('order-status-current').textContent=`${item.order.id} | Current status: ${orderStatuses.get(item.phase)}`;
        statusForm.querySelectorAll('[name="order_status"]').forEach(radio=>{radio.checked=radio.value===item.phase;});
        $('order-status-error').textContent='';
        if(!statusDialog.open)statusDialog.showModal();
    });
    statusDialog.addEventListener('close',()=>{statusOrderId=null;});
    statusForm.addEventListener('submit',async event=>{
        event.preventDefault();if(statusSaving)return;
        const item=state().activeOrders.find(item=>item.order.id===statusOrderId);
        if(!item) { $('order-status-error').textContent='This order is no longer active.';return; }
        const value=statusForm.querySelector('[name="order_status"]:checked')?.value;
        if(!orderStatuses.has(value)&&value!=='completed_pickup') { $('order-status-error').textContent='Select a status.';return; }
        if(['completed','completed_pickup'].includes(value)) {
            const timingError=deliveryCompletionReason(item.order);
            if(timingError){$('order-status-error').textContent=timingError;return;}
        }
        if(value===item.phase) {statusDialog.close();return;}
        statusSaving=true;$('save-order-status').disabled=true;
        try {
            // Both completion flows move the order into history after the delivery form is saved.
            if(value==='cancelled')openCancellation(item.order);
            else if(value==='completed_pickup'){statusDialog.close();openPodSubmission(item.order,true);}
            else if(value==='completed') {statusDialog.close();await change(value,item.order);}
            else if(await change(value,item.order))statusDialog.close();
            else $('order-status-error').textContent='Could not update this order. Please try again.';
        } catch { $('order-status-error').textContent='Could not update this order. Please try again.'; }
        finally {statusSaving=false;$('save-order-status').disabled=false;}
    });
    // WP4: o estafeta regista o peso real na recolha. Se for maior do que o declarado, o servidor recalcula o preço e põe a encomenda em RTO.
    function canReweigh(order){
        const item=state().activeOrders.find(item=>item.order.id===order.id);
        return item?.phase==='picked_up'&&item.order.actualWeight==null&&['assigned','in_transit'].includes(item.order.orderStatus);
    }
    function openReweigh(order){
        if(!canReweigh(order))return;
        const dialog=el('dialog','courier-dialog'),form=el('form'),group=el('div','form-group'),label=el('label','','Real weight (kg) *'),input=el('input'),msg=el('p','profile-feedback'),actions=el('div','dialog-actions'),cancel=el('button','back-button','Cancel'),save=el('button','next-button','Save weight');
        input.type='number';input.min='0.01';input.step='0.01';input.required=true;input.id='reweigh-weight';label.htmlFor=input.id;
        cancel.type='button';save.type='submit';msg.setAttribute('role','status');
        group.append(label,input);actions.append(cancel,save);
        form.append(el('h2','',`Re-weigh ${order.id}`),el('p','',`Declared weight: ${amount(order.weight,'kg')}`),group,msg,actions);
        dialog.append(form);document.body.append(dialog);
        cancel.addEventListener('click',()=>dialog.close());dialog.addEventListener('close',()=>dialog.remove());
        form.addEventListener('submit',async event=>{
            event.preventDefault();if(!canReweigh(order)){msg.textContent='Weighing is only allowed at the Picked up stage.';return;}if(!form.reportValidity())return;save.disabled=true;msg.textContent='Saving…';
            try{
                const response=await fetch('backend/api/reweigh.php?action=measure',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:order.databaseId,actual_weight_kg:Number(input.value)})}),data=await response.json();
                if(!response.ok||!data.ok)throw Error(data.error||'Could not save the weight.');
                dialog.close();await loadCourierOrders();
                notify(data.rto?{type:'status',title:'Order on hold (RTO)',message:`${order.id}: ${data.reason}`,target:'orders',orderId:order.id}
                               :{type:'status',title:'Weight recorded',message:`${order.id}: ${amount(data.actual_weight_kg,'kg')} does not require an extra payment under the current ${data.weight_margin_percent}% weight margin.`,target:'orders',orderId:order.id});
            }catch(error){msg.textContent=error.message;save.disabled=false;}
        });
        dialog.showModal();
    }
    // WP2: o estafeta escolhe várias encomendas ativas e o veículo; o servidor valida o peso e o volume totais
    function openCombineRoute(){
        const candidates=state().activeOrders.map(item=>item.order).filter(order=>['assigned','in_transit'].includes(order.orderStatus));
        if(candidates.length<2)return;
        const chosen=[],vehicles=fleetVehicles().filter(vehicle=>vehicle.approved);
        const dialog=el('dialog','courier-dialog'),form=el('form'),msg=el('p','profile-feedback'),summary=el('p','combine-summary');msg.setAttribute('role','status');summary.setAttribute('aria-live','polite');
        const sequenceBox=el('fieldset','combine-group'),recommendedSequence=el('p','combine-summary');
        sequenceBox.hidden=true;sequenceBox.append(el('legend','','3. Optimized route'),recommendedSequence);
        const stopText=stops=>stops.map(stop=>`${stop.kind==='pickup'?'Pickup':'Delivery'} ${stop.order}`).join(' \u2192 ');

        const ordersBox=el('fieldset','combine-group');ordersBox.append(el('legend','','1. Select the orders to combine'));
        for(const order of candidates){
            const label=el('label','combine-option'),box=el('input');box.type='checkbox';
            box.addEventListener('change',()=>{const index=chosen.indexOf(order);if(box.checked&&index<0)chosen.push(order);if(!box.checked&&index>=0)chosen.splice(index,1);update();});
            label.append(box,el('span','',`${order.id} \u00b7 ${order.origin} \u2192 ${order.destination} \u00b7 ${amount(order.weight,'kg')} / ${amount(order.volume,'m\u00b3')}`));ordersBox.append(label);
        }
        const vehicleBox=el('fieldset','combine-group');vehicleBox.append(el('legend','','2. Choose the vehicle for the whole route'));
        for(const vehicle of vehicles){
            const label=el('label','combine-option'),radio=el('input');radio.type='radio';radio.name='combine_vehicle';radio.value=vehicle.id;radio.addEventListener('change',update);
            label.append(radio,el('span','',`${vehicle.name} \u00b7 ${vehicle.plate} \u00b7 limit ${amount(vehicle.maxWeight,'kg')} / ${amount(vehicle.maxVolume,'m\u00b3')}`));vehicleBox.append(label);
        }
        if(!vehicles.length)vehicleBox.append(el('p','','No approved vehicle is available.'));
        const selectedVehicle=()=>vehicles.find(vehicle=>vehicle.id===form.querySelector('[name="combine_vehicle"]:checked')?.value);
        let previewVersion=0,previewController;
        async function update(){
            const version=++previewVersion;previewController?.abort();msg.textContent='';sequenceBox.hidden=true;
            const weight=chosen.reduce((total,order)=>total+(order.actualWeight??order.weight??0),0),volume=chosen.reduce((total,order)=>total+(order.volume||0),0),vehicle=selectedVehicle();
            summary.textContent=chosen.length<2?'Select at least two orders.':`Selected orders: ${chosen.map(order=>order.id).join(', ')} | Total: ${amount(weight,'kg')} / ${amount(volume,'m\u00b3')}`+(vehicle?` | Vehicle limit: ${amount(vehicle.maxWeight,'kg')} / ${amount(vehicle.maxVolume,'m\u00b3')}`:'');
            summary.classList.toggle('is-over',!!vehicle&&chosen.length>1&&(weight>vehicle.maxWeight+1e-8||volume>vehicle.maxVolume+1e-8));
            if(chosen.length<2||!vehicle)return;
            msg.textContent='Calculating the optimized route...';
            const controller=new AbortController();previewController=controller;
            const timeout=setTimeout(()=>controller.abort(),25000);
            try{
                const response=await fetch('backend/api/routes.php?action=preview',{method:'POST',headers:{'Content-Type':'application/json'},signal:controller.signal,body:JSON.stringify({order_ids:chosen.map(order=>order.databaseId),vehicle_id:Number(vehicle.id)})}),data=await response.json();
                if(version!==previewVersion)return;
                if(!response.ok||!data.ok)throw Error(data.error||'Could not check the current vehicle load.');
                msg.textContent='';
                summary.textContent=`Selected orders: ${chosen.map(order=>order.id).join(', ')} | Selected: ${amount(data.selected_weight_kg,'kg')} / ${amount(data.selected_volume_m3,'m\u00b3')}`+(data.other_order_count?` | Other active orders (${data.other_order_count}): ${amount(data.other_weight_kg,'kg')} / ${amount(data.other_volume_m3,'m\u00b3')}`:'')+` | Vehicle total: ${amount(data.weight_kg,'kg')} / ${amount(data.volume_m3,'m\u00b3')} | Vehicle limit: ${amount(data.max_weight_kg,'kg')} / ${amount(data.max_vol_m3,'m\u00b3')}`;
                summary.classList.toggle('is-over',!data.fits);
                if(data.route_plan){
                    const plan=data.route_plan;sequenceBox.hidden=false;
                    recommendedSequence.textContent=stopText(plan.stops)+` | ${amount(plan.distance_km,'km')}`;
                    if(plan.matrix_source==='haversine')recommendedSequence.textContent+=' | Estimated sequence: road distances are temporarily unavailable.';
                    if(plan.routing_source!=='osrm_route')recommendedSequence.textContent+=' | Road geometry is temporarily unavailable.';
                }

                if(!data.fits)msg.textContent='The current or individual order load exceeds the vehicle capacity. Choose another vehicle or fewer orders.';
            }catch(error){if(version===previewVersion)msg.textContent='Could not check current capacity. '+(error.name==='AbortError'?'Please try again.':error.message);}
            finally{clearTimeout(timeout);}

        }
        const actions=el('div','dialog-actions'),cancel=el('button','back-button','Cancel'),save=el('button','next-button','Combine route');cancel.type='button';save.type='submit';actions.append(cancel,save);
        form.append(el('h2','','Combine orders into one route'),el('p','','Select the orders to combine and choose the vehicle. The stop sequence is optimized automatically to reduce distance and fuel use, respecting vehicle capacity, pickup before delivery and completed stops.'),ordersBox,vehicleBox,summary,sequenceBox,msg,actions);
        dialog.append(form);document.body.append(dialog);
        cancel.addEventListener('click',()=>dialog.close());dialog.addEventListener('close',()=>{previewVersion++;previewController?.abort();dialog.remove();});
        form.addEventListener('submit',async event=>{
            event.preventDefault();
            const vehicle=selectedVehicle();
            if(chosen.length<2){msg.textContent='Select at least two orders.';return;}
            if(!vehicle){msg.textContent='Choose the vehicle for the route.';return;}
            previewVersion++;previewController?.abort();save.disabled=true;msg.textContent='Checking capacity and combining…';
            try{
                const response=await fetch('backend/api/routes.php?action=merge',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_ids:chosen.map(order=>order.databaseId),vehicle_id:Number(vehicle.id)})}),data=await response.json();
                if(!response.ok||!data.ok)throw Error(data.error||'Could not combine these orders.');
                dialog.close();await loadCourierOrders();
                const current=state();current.selectedOrderId=chosen[0].id;write(key,current);render();
                notify({type:'order',title:'Route combined',message:`${chosen.map(order=>order.id).join(', ')} now share route R-${data.route_id} (${amount(data.selected_weight_kg,'kg')} of ${amount(data.max_weight_kg,'kg')}).`,target:'orders',orderId:chosen[0].id});
            }catch(error){msg.textContent=error.message;save.disabled=false;}
        });
        update();dialog.showModal();
    }
    const cancellationDialog=$('order-cancel-dialog'),cancellationForm=$('order-cancel-form');
    let cancellationOrderId=null,cancellationSaving=false;
    for(const [value,label]of cancellationReasons) {
        const option=el('option','',label);option.value=value;$('order-cancel-reason').append(option);
    }
    function openCancellation(order) {
        cancellationOrderId=order.id;cancellationForm.reset();
        for(const id of ['order-cancel-reason','order-cancel-note'])$(id).removeAttribute('aria-invalid');
        for(const id of ['order-cancel-reason-error','order-cancel-note-error','order-cancel-error'])$(id).textContent='';
        $('order-cancel-id').textContent=order.id;
        statusDialog.close();cancellationDialog.showModal();
    }
    statusForm.addEventListener('change',event=>{
        if(event.target.name!=='order_status'||event.target.value!=='cancelled')return;
        const item=state().activeOrders.find(item=>item.order.id===statusOrderId);
        if(item)openCancellation(item.order);
    });
    cancellationDialog.addEventListener('cancel',event=>{if(cancellationSaving)event.preventDefault();});
    cancellationDialog.addEventListener('close',()=>{cancellationOrderId=null;});
    for(const id of ['order-cancel-reason','order-cancel-note'])$(id).addEventListener('input',()=>{
        $(id).removeAttribute('aria-invalid');$(`${id}-error`).textContent='';
    });
    cancellationForm.addEventListener('submit',async event=>{
        event.preventDefault();if(cancellationSaving)return;
        const item=state().activeOrders.find(item=>item.order.id===cancellationOrderId);
        if(!item){$('order-cancel-error').textContent='This order is no longer active.';return;}
        const reason=$('order-cancel-reason').value,note=$('order-cancel-note').value.trim();
        const reasonError=!cancellationReasons.has(reason),noteError=note.length>1000;
        $('order-cancel-reason-error').textContent=reasonError?'Select a cancellation reason.':'';
        $('order-cancel-note-error').textContent=noteError?'Use no more than 1,000 characters.':'';
        $('order-cancel-reason').setAttribute('aria-invalid',String(reasonError));
        $('order-cancel-note').setAttribute('aria-invalid',String(noteError));
        if(reasonError||noteError){$(reasonError?'order-cancel-reason':'order-cancel-note').focus();return;}
        cancellationSaving=true;
        const controls=[...cancellationDialog.querySelectorAll('button,input,select,textarea')];controls.forEach(control=>{control.disabled=true;});
        try {
            if(!await change('cancelled',item.order,null,null,{reason,note}))throw new Error('This order could not be cancelled. Please try again.');
            $('orders-search').value='';renderHistory();cancellationDialog.close();
            $('history-title').tabIndex=-1;$('history-title').focus({preventScroll:true});
            $('completed-orders').scrollIntoView({behavior:'smooth',block:'start'});
        } catch(error){$('order-cancel-error').textContent=error.message;}
        finally {cancellationSaving=false;controls.forEach(control=>{control.disabled=false;});}
    });

    function renderHomeActiveOrders(s) {
        const fragment=document.createDocumentFragment();
        for(const item of s.activeOrders) {
            const order=item.order,card=el('a','active-delivery-link'),heading=el('div','home-order-heading');
            card.href='#orders';heading.append(el('strong','',order.id),serviceBadge(order));
            const timing=el('dl','home-order-timing');
            for(const [label,value]of [['Pickup',order.pickupAt],[serviceType(order)==='express'?'Deliver by':'Deliver no earlier than',order.expectedDeliveryAt]]) {
                const part=el('div'),time=el('time','',dateTime(value)),date=new Date(value);
                if(Number.isFinite(date.getTime()))time.dateTime=date.toISOString();
                const detail=el('dd');detail.append(time);part.append(el('dt','',label),detail);timing.append(part);
            }
            const footer=el('div','home-order-footer');
            footer.append(el('span','status-badge status-live',orderStatuses.get(item.phase)),el('span','hero-delivery-action','View delivery \u2192'));
            card.append(heading,el('span','home-active-destination',`Destination: ${order.dropoff || order.destination}`),timing,footer);
            card.addEventListener('click',()=>{
                const current=state();
                if(!current.activeOrders.some(active=>active.order.id===order.id))return;
                current.selectedOrderId=order.id;write(key,current);render();
            });
            fragment.append(card);
        }
        $('home-active-orders-list').replaceChildren(fragment);
        $('home-active-orders-empty').hidden=s.activeOrders.length>0;
        $('home-active-orders-count').textContent=String(s.activeOrders.length);
        $('home-active-orders-all').hidden=!s.activeOrders.length;
    }
    function renderActiveOrders(s) {
        const fragment=document.createDocumentFragment();
        for(const item of s.activeOrders) {
            const order=item.order,button=el('button','active-order-choice');
            button.type='button';button.dataset.orderId=order.id;
            button.setAttribute('aria-pressed',String(order.id===s.selectedOrderId));
            button.setAttribute('aria-controls','active-orders');
            button.append(el('strong','',order.id),el('span','active-choice-route',`${order.origin} \u2192 ${order.destination}`),el('span','active-choice-status',orderStatuses.get(item.phase)));
            button.append(el('span','active-choice-vehicle',order.vehicle),details(order,true,true));
            const mates=s.activeOrders.filter(item=>order.routeId&&item.order.routeId===order.routeId).length;
            if(mates>1)button.append(el('span','active-choice-route',`Route R-${order.routeId} \u00b7 stop ${order.stopSequence} of ${mates}`));
            button.addEventListener('click',()=>{
                const current=state();
                if(!current.activeOrders.some(item=>item.order.id===order.id))return;
                current.selectedOrderId=order.id;write(key,current);
                render();
                $('active-order-id').tabIndex=-1;$('active-order-id').focus({preventScroll:true});
            });
            fragment.append(button);
        }
        $('active-orders-list').replaceChildren(fragment);
        $('active-orders-count').textContent=String(s.activeOrders.length);
        $('active-orders-list-empty').hidden=s.activeOrders.length>0;
    }
    const incidentForm=$('incident-form'),incidentOrder=$('incident-order');
    function renderIncidentOrders(s) {
        const previous=incidentOrder.value;
        const fragment=document.createDocumentFragment();
        const placeholder=el('option','',s.activeOrders.length?'Select an active order':'No active orders available');
        placeholder.value='';fragment.append(placeholder);
        for(const item of s.activeOrders) {
            const order=item.order,option=el('option','',`${order.id} · ${order.origin} → ${order.destination}`);
            option.value=order.id;fragment.append(option);
        }
        incidentOrder.replaceChildren(fragment);
        const stillActive=s.activeOrders.some(item=>item.order.id===previous);
        incidentOrder.value=stillActive?previous:'';
        incidentOrder.setCustomValidity('');
        $('incident-order-hint').textContent=!s.activeOrders.length?'You need an active order to submit an incident.':previous&&!stillActive?'The previously selected order is no longer active. Choose another order.':'';
        incidentForm.querySelector('[type="submit"]').disabled=!s.activeOrders.length;
    }
    incidentOrder.addEventListener('change',()=>{
        incidentOrder.setCustomValidity('');$('incident-order-hint').textContent='';
        incidentForm.querySelector('[role="status"]').textContent='';

    });
    const sosNotification=$('sos-success-notification');
    $('close-sos-notification').addEventListener('click',()=>{
        sosNotification.hidden=true;
        $('sos-success-message').textContent='';
        const heading=document.querySelector('[data-courier-view]:not([hidden]) h1');
        if(heading) { heading.tabIndex=-1;heading.focus({preventScroll:true}); }
    });
    incidentForm.noValidate=true;
    incidentForm.addEventListener('submit',async event=>{
        event.preventDefault();
        for(const field of incidentForm.querySelectorAll('[required]')) {
            field.setCustomValidity(!field.value.trim()?'This field is required.':'');
        }
        const active=state().activeOrders.some(item=>item.order.id===incidentOrder.value);
        if(incidentOrder.value && !active)incidentOrder.setCustomValidity('Select an active order.');
        if(!incidentForm.reportValidity())return;
        if (incidentForm.dataset.sending) return;
        incidentForm.dataset.sending='1';
        const button=incidentForm.querySelector('[type="submit"]'),feedback=incidentForm.querySelector('[role="status"]');
        button.disabled=true;feedback.textContent='Submitting SOS...';
        try {
            const orderId=incidentOrder.value;
            const response=await fetch('backend/api/orders.php?action=sos',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:Number(orderId.replace('ORD-','')),category:$('incident-category').value,delivery_outlook:$('incident-outlook').value,address:$('incident-address').value,description:$('incident-description').value})});
            const result=await response.json();
            if(!response.ok||!result.ok)throw Error(result.error||'Could not submit SOS.');
            feedback.textContent='';sosNotification.hidden=false;
            $('sos-success-message').textContent='Your SOS request has been submitted successfully.';
            notify({type:'sos',title:'SOS request submitted',message:`Incident reported for ${orderId}.`,target:'orders',orderId});
            location.hash='home';
        } catch(error) {feedback.textContent=error.message;}
        finally {delete incidentForm.dataset.sending;button.disabled=false;}
    });
    const sosHistory=el('div',''),sosHistoryHeading=el('h3','','SOS history');
    incidentForm.after(sosHistoryHeading,sosHistory);
    let sosHistoryLoading=false,sosHistorySignature=null;
    async function loadSosHistory(){
        if(sosHistoryLoading||document.hidden)return;sosHistoryLoading=true;
        try{
            const response=await fetch('backend/api/orders.php?action=courier_sos',{cache:'no-store'}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not load SOS history.');
            const signature=JSON.stringify(data.incidents);if(signature===sosHistorySignature)return;
            const fragment=document.createDocumentFragment();
            const assessments={can_complete:'Can complete',can_complete_delayed:'Can complete with a delay',cannot_complete:'Cannot complete'};
            for(const incident of data.incidents){
                const card=el('div','form-group'),heading=el('strong','',`ORD-${incident.order_id} / SOS-${incident.incident_id}`);
                card.append(heading);
                for(const text of [`Reported: ${incident.reported_at}`,`Assessment: ${assessments[incident.delivery_outlook]||'Not provided'}`,`Location: ${incident.incident_address||'Not provided'}`,incident.incident_description,`Status: ${incident.status}`,incident.resolution_action?`Staff decision: ${incident.resolution_action==='continue_delivery'?'Continue with current courier':'Return to pending'} / ${incident.staff_name||'Staff'} / ${incident.resolved_at}`:'Awaiting staff decision']){
                    const line=el('p','',text);line.style.whiteSpace='pre-wrap';card.append(line);
                }
                fragment.append(card);
            }
            if(!data.incidents.length)fragment.append(el('p','','No SOS incidents reported.'));
            sosHistory.replaceChildren(fragment);sosHistorySignature=signature;
        }catch(error){if(sosHistorySignature===null)sosHistory.textContent=error.message;}
        finally{sosHistoryLoading=false;}
    }
    loadSosHistory();setInterval(loadSosHistory,3000);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)loadSosHistory();});
    const deliveryRoute=createDeliveryRoute();
    function createDeliveryRoute() {
        const services={geocode:'https://photon.komoot.io/api/',route:'https://router.project-osrm.org/route/v1/driving/',tiles:'https://tile.openstreetmap.org/{z}/{x}/{y}.png'};
        const container=$('delivery-map'),status=$('delivery-map-status'),retry=$('retry-delivery-route');
        const geocodes=new Map(),routes=new Map();
        const localFile=location.protocol==='file:';
        let order=null,routeKey='',loadedKey='',busyKey='',failedKey='',version=0,map,layers,tiles,library,mapBounds=null,backgroundError=false;
        let geocodeQueue=Promise.resolve(),lastGeocode=0;
        const validCoordinates=point=>Array.isArray(point)&&point.length===2&&point.every(Number.isFinite)&&Math.abs(point[0])<=180&&Math.abs(point[1])<=90;
        const latLng=point=>[point[1],point[0]];
        function cached(cache,key,load) {
            if(!cache.has(key)) {
                const promise=load().catch(error=>{if(cache.get(key)===promise)cache.delete(key);throw error;});
                cache.set(key,promise);
            }
            return cache.get(key);
        }
        function loadMapAsset(type,url,integrity) {
            return new Promise((resolve,reject)=>{
                const element=document.createElement(type);
                if(type==='link'){element.rel='stylesheet';element.href=url;}else element.src=url;
                element.integrity=integrity;element.crossOrigin='anonymous';
                const timer=setTimeout(()=>{element.remove();reject(new Error('Leaflet took too long to load. Please try again.'));},15000);
                element.onload=()=>{clearTimeout(timer);resolve();};
                element.onerror=()=>{clearTimeout(timer);element.remove();reject(new Error('Leaflet could not be loaded. Please try again.'));};
                document.head.append(element);
            });
        }
        function mapLibrary() {
            if(!library)library=Promise.all([
                loadMapAsset('link','https://unpkg.com/leaflet@1.9.4/dist/leaflet.css','sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY='),
                loadMapAsset('script','https://unpkg.com/leaflet@1.9.4/dist/leaflet.js','sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=')
            ]).then(()=>{if(!window.L)throw new Error('Leaflet is unavailable.');return window.L;}).catch(error=>{library=null;throw error;});
            return library;
        }
        function prepareMap(L) {
            if(map)return;
            map=L.map(container,{scrollWheelZoom:false,zoomAnimation:false});
            layers=L.layerGroup().addTo(map);
            // OSM documents X-Requested-With for file:// applications without an HTTP Referer.
            // https://wiki.openstreetmap.org/wiki/Referer#Leaflet
            // Keep browser caching and the real browser identity; never spoof a Referer.
            const options={maxZoom:19,referrerPolicy:'strict-origin-when-cross-origin',updateWhenIdle:true,updateWhenZooming:false,keepBuffer:1,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'};
            if(localFile) {
                const IdentifiedTiles=L.TileLayer.extend({
                    createTile(coords,done) {
                        const image=document.createElement('img');image.alt='';image.setAttribute('role','presentation');
                        const controller=new AbortController();
                        let objectURL=null,removed=false;
                        const timeout=setTimeout(()=>controller.abort(),15000);
                        const release=()=>{if(objectURL){URL.revokeObjectURL(objectURL);objectURL=null;}};
                        image.cmsRelease=()=>{removed=true;controller.abort();clearTimeout(timeout);image.onload=image.onerror=null;release();};
                        image.onload=()=>{release();if(!removed)done(null,image);};
                        image.onerror=()=>{release();if(!removed)done(new Error('The map tile could not be displayed.'),image);};
                        fetch(this.getTileUrl(coords),{signal:controller.signal,credentials:'omit',headers:{'X-Requested-With':'CMS-Courier/EIS-2627-G007'}})
                            .then(response=>{if(!response.ok)throw new Error('The map tile is unavailable.');return response.blob();})
                            .then(blob=>{if(removed)return;objectURL=URL.createObjectURL(blob);image.src=objectURL;})
                            .catch(error=>{if(!removed)done(error,image);})
                            .finally(()=>clearTimeout(timeout));
                        return image;
                    }
                });
                tiles=new IdentifiedTiles(services.tiles,options);
                tiles.on('tileunload',event=>event.tile.cmsRelease?.());
            } else tiles=L.tileLayer(services.tiles,options);
            let tileErrors=0;
            tiles.on('loading',()=>{tileErrors=0;});
            tiles.on('tileerror',()=>{tileErrors++;backgroundError=true;status.textContent='OpenStreetMap tiles could not be loaded. Please try again later.';retry.hidden=false;});
            tiles.on('load',()=>{
                backgroundError=tileErrors>0;
                if(!backgroundError&&loadedKey===routeKey&&!order?.routePlan){status.textContent='Road route from pickup to destination. Driving time excludes live traffic.';retry.hidden=true;}
            });
            tiles.addTo(map);
        }

        async function mapRequest(url) {
            const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);
            try {
                const response=await fetch(url,{signal:controller.signal,credentials:'omit'});
                if(response.status===429)throw new Error('The route service is busy. Please try again shortly.');
                if(!response.ok)throw new Error('The route service is temporarily unavailable.');
                return await response.json();
            } catch(error) {
                if(error.name==='AbortError')throw new Error('The route request timed out. Please try again.');
                throw error;
            } finally {clearTimeout(timer);}
        }
        function address(street,city) {
            const value=String(street||city||'').trim();
            if(!value)throw new Error('A pickup and destination address are required.');
            return value+(city&&!value.toLowerCase().includes(city.toLowerCase())?`, ${city}`:'')+', Portugal';
        }
        function geocode(query) {
            return cached(geocodes,query,()=>{
                const task=geocodeQueue.then(async()=>{
                    const pause=Math.max(0,1100-(Date.now()-lastGeocode));
                    if(pause)await new Promise(resolve=>setTimeout(resolve,pause));
                    lastGeocode=Date.now();
                    const url=new URL(services.geocode);
                    url.search=new URLSearchParams({q:query,limit:'3',countrycode:'PT',lang:'en'}).toString();
                    const result=await mapRequest(url);
                    const feature=result.features?.find(feature=>feature.geometry?.type==='Point'&&validCoordinates(feature.geometry.coordinates)&&(!feature.properties?.countrycode||feature.properties.countrycode.toUpperCase()==='PT'));
                    if(!feature)throw new Error(`Address not found: ${query}.`);
                    return feature.geometry.coordinates;
                });
                geocodeQueue=task.catch(()=>{});return task;
            });
        }
        function clear() {
            layers?.clearLayers();mapBounds=null;loadedKey='';
            $('tracking-distance').textContent='\u2014';
        }
        function addMarker(L,point,label,street,destination=false,mark='') {
            const popup=document.createElement('div');
            const title=document.createElement('strong');title.textContent=label;
            const text=document.createElement('p');text.textContent=street;popup.append(title,text);
            const icon=L.divIcon({className:`delivery-map-marker${destination?' delivery-map-destination':''}${mark?' is-stop':''}`,html:`<span aria-hidden="true">${mark||(destination?'D':'P')}</span>`,iconSize:[30,30],iconAnchor:[15,15]});
            L.marker(latLng(point),{icon,title:label,alt:label,keyboard:true}).bindPopup(popup).bindTooltip(label,{direction:'top'}).addTo(layers);
        }
        async function refresh() {
            if(!order||container.closest('[data-courier-view]').hidden)return;
            if(order.routePlan&&!order.routePlan.geometry){status.textContent='Loading the saved route from the server...';retry.hidden=false;return;}
            map?.invalidateSize({pan:false});
            if(loadedKey===routeKey||busyKey===routeKey||failedKey===routeKey)return;
            const selected=order,key=routeKey,token=version;busyKey=key;retry.hidden=true;
            status.textContent='Loading OpenStreetMap\u2026';container.setAttribute('aria-busy','true');
            try {
                const L=await mapLibrary();if(token!==version)return;
                prepareMap(L);layers.clearLayers();
                if(selected.routeOptimizationError)throw new Error(selected.routeOptimizationError);
                // WP2: rota com várias encomendas -> todas as recolhas e depois todas as entregas, pela ordem da rota (OSRM)
                if(Array.isArray(selected.routeStops)&&selected.routeStops.length>=2) {
                    status.textContent='Locating the route stops\u2026';
                    const points=[];
                    for(const stop of selected.routeStops) {
                        const point=validCoordinates(stop.point)?stop.point:await geocode(address(stop.address,''));
                        if(token!==version)return;
                        points.push(point);
                        addMarker(L,point,`${stop.sequence?'Stop '+stop.sequence+': ':''}${stop.kind==='pickup'?'Pickup':'Drop-off'} ${stop.n} \u00b7 ${stop.order}`,stop.address,stop.kind==='dropoff',`${stop.kind==='pickup'?'P':'D'}${stop.n}`);
                    }
                    mapBounds=L.latLngBounds(points.map(latLng));resizeMap(true);
                    if(selected.routePlan){
                        const plan=selected.routePlan,geometry=plan.geometry;
                        if(geometry?.type!=='LineString'||!Array.isArray(geometry.coordinates)||geometry.coordinates.length<2||!geometry.coordinates.every(validCoordinates))throw new Error('Stored route geometry is unavailable.');
                        const schematic=plan.routing_source!=='osrm_route';
                        const line=L.polyline(geometry.coordinates.map(latLng),{color:'#13866d',weight:5,opacity:.9,...(schematic?{dashArray:'6 8'}:{})}).addTo(layers);
                        mapBounds=line.getBounds();resizeMap(true);
                        $('tracking-distance').textContent=`${plan.routing_source==='haversine'?'~ ':''}${new Intl.NumberFormat('pt-PT',{maximumFractionDigits:1}).format(plan.distance_km)} km`;
                        status.textContent=schematic?'Saved stop sequence. Road geometry unavailable; the dashed line is schematic.':`${plan.selection_mode==='manual'?'Your selected':'Recommended'} road route: ${plan.stops.length} stops. Pickup precedence and vehicle capacity are respected.`;
                        retry.hidden=!backgroundError&&!schematic&&plan.matrix_source==='osrm';loadedKey=key;return;
                    }
                    status.textContent='Calculating the multi-stop road route\u2026';
                    const route=await cached(routes,key,async()=>{
                        const data=await mapRequest(`${services.route}${points.map(point=>point.join(',')).join(';')}?overview=full&geometries=geojson&steps=false`),value=data.routes?.[0];
                        if(data.code!=='Ok'||value?.geometry?.type!=='LineString'||!Array.isArray(value.geometry.coordinates)||value.geometry.coordinates.length<2||!value.geometry.coordinates.every(validCoordinates)||!Number.isFinite(value.distance))throw new Error('No road route was found between these stops.');
                        return value;
                    });
                    if(token!==version)return;
                    const line=L.polyline(route.geometry.coordinates.map(latLng),{color:'#13866d',weight:5,opacity:.9}).addTo(layers);
                    mapBounds=line.getBounds();resizeMap(true);
                    $('tracking-distance').textContent=`${new Intl.NumberFormat('pt-PT',{maximumFractionDigits:1}).format(route.distance/1000)} km`;
                    status.textContent=`Multi-stop road route: ${selected.routeStops.length} stops in your saved sequence. Driving time excludes live traffic.`;
                    retry.hidden=!backgroundError;loadedKey=key;return;
                }
                status.textContent='Locating pickup and destination\u2026';
                // Reuse the order-creation marker when GeoJSON [longitude, latitude] coordinates are supplied.
                const start=validCoordinates(selected.pickupCoordinates)?selected.pickupCoordinates:await geocode(address(selected.pickup,selected.origin));
                if(token!==version)return;
                addMarker(L,start,'Pickup',selected.pickup);map.setView(latLng(start),14,{animate:false});
                const end=validCoordinates(selected.dropoffCoordinates)?selected.dropoffCoordinates:await geocode(address(selected.dropoff,selected.destination));
                if(token!==version)return;
                addMarker(L,end,'Destination',selected.dropoff,true);
                mapBounds=L.latLngBounds([latLng(start),latLng(end)]);
                resizeMap(true);
                status.textContent='Calculating the road route\u2026';
                const route=await cached(routes,key,async()=>{
                    const data=await mapRequest(`${services.route}${start.join(',')};${end.join(',')}?overview=full&geometries=geojson&steps=false`),value=data.routes?.[0];
                    if(data.code!=='Ok'||value?.geometry?.type!=='LineString'||value.geometry.coordinates?.length<2||!Array.isArray(value?.geometry?.coordinates)||!value.geometry.coordinates.every(validCoordinates)||!Number.isFinite(value.distance)||value.distance<0||!Number.isFinite(value.duration)||value.duration<0)throw new Error('No road route was found between these addresses.');
                    return value;
                });
                if(token!==version)return;
                selected.distance=route.distance/1000;
                const line=L.polyline(route.geometry.coordinates.map(latLng),{color:'#13866d',weight:5,opacity:.9}).addTo(layers);
                mapBounds=line.getBounds();resizeMap(true);
                $('tracking-distance').textContent=`${new Intl.NumberFormat('pt-PT',{maximumFractionDigits:1}).format(route.distance/1000)} km`;
                status.textContent=backgroundError?'The route is ready, but OpenStreetMap tiles could not be loaded. Please try again later.':'Road route from pickup to destination. Driving time excludes live traffic.';
                retry.hidden=!backgroundError;loadedKey=key;
            } catch(error) {
                if(token!==version)return;
                // Retain any located markers if routing fails: the order location still remains visible.
                status.textContent=error instanceof TypeError?'Could not contact the route service. Located markers remain available. Please try again.':error.message;
                failedKey=key;retry.hidden=false;
            } finally {
                if(busyKey===key)busyKey='';
                if(token===version)container.setAttribute('aria-busy','false');
            }
        }
        retry.addEventListener('click',async()=>{
            if(backgroundError)tiles?.redraw();
            if(order?.routeId&&(order.routePlan||order.routeOptimizationError)){
                retry.disabled=true;status.textContent='Refreshing the saved route...';
                try{
                    const response=await fetch('backend/api/routes.php?action=optimize',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({route_id:order.routeId})}),data=await response.json();
                    if(!response.ok||!data.ok||!data.route_plan)throw Error(data.error||'Could not optimize this route.');
                    optimizedRoutePlans.set(order.routeId,data.route_plan);routeKey='';loadedKey='';failedKey='';render();
                }catch(error){status.textContent=error.message;retry.hidden=false;}
                finally{retry.disabled=false;}
            }else{loadedKey='';failedKey='';refresh();}
        });
        function resizeMap(fit=false) {
            if(!map||container.closest('[data-courier-view]').hidden)return;
            map.invalidateSize({pan:false});
            if(fit&&mapBounds)map.fitBounds(mapBounds,{padding:[35,35],maxZoom:16,animate:false});
        }
        window.addEventListener('hashchange',()=>requestAnimationFrame(()=>{resizeMap(true);refresh();}));
        if(window.ResizeObserver)new ResizeObserver(()=>resizeMap(true)).observe(container);
        return {update(next) {
            const key=next?JSON.stringify([next.id,next.pickup,next.origin,next.dropoff,next.destination,next.pickupCoordinates,next.dropoffCoordinates,next.routePlan?.signature,next.routePlan?.optimized_at,next.routePlan?.routing_source,next.routePlan?.distance_km,!!next.routePlan?.geometry,next.routeOptimizationError,(next.routeStops||[]).map(stop=>stop.kind+stop.order+!!stop.completed)]):'';
            if(key!==routeKey){version++;routeKey=key;order=next;failedKey='';clear();retry.hidden=true;container.setAttribute('aria-busy','false');}
            refresh();
        }};
    }
    function render() {
        const s=state(),selection=selectedOrder(s),active=selection?.order,phase=selection?.phase;
        const online=isAvailable();
        const pending=online ? catalog().filter(o=>!s.handled[o.requestKey]) : [];
        const fragment=document.createDocumentFragment();
        for(const order of pending) {
            const card=el('article','available-order');
            const heading=el('div','available-order-heading');
            heading.append(el('span','new-order-badge','New delivery'),serviceBadge(order));
            card.append(heading,el('h3','order-route',`${order.origin} → ${order.destination}`),details(order, true));
            // Priority offer: expiry comes from the server and the Admin settings.
            if(order.deadline){const timer=el('p','offer-countdown',offerCountdownText(order.deadline));timer.dataset.deadline=String(order.deadline);card.append(timer);if(Number.isFinite(order.offerDistance))card.append(el('p','offer-distance',`You are the nearest courier: ${amount(order.offerDistance,'km')} from the pickup (Haversine)`));}
            else if(order.openToAll)card.append(el('p','offer-open','Open to all couriers \u00b7 the first to accept gets it'));
            const actions=el('div','available-order-actions');
            const hasCapacity=fleetVehicles().some(vehicle=>vehicleCapacity(vehicle,order,s).eligible);
            const modeReason=orderEligibilityReason(order);
            for(const action of ['accept','reject']) {
                const button=el('button',action==='accept'?'next-button accept-order':'back-button reject-order',action==='accept'?'Accept Order':'');
                if(action==='reject') {
                    const icon=document.createElementNS('http://www.w3.org/2000/svg','svg');
                    icon.setAttribute('viewBox','0 0 24 24');
                    icon.setAttribute('aria-hidden','true');
                    const path=document.createElementNS('http://www.w3.org/2000/svg','path');
                    path.setAttribute('d','M6 6L18 18M18 6L6 18');
                    icon.append(path);button.append(icon);
                }
                button.type='button';button.disabled=action==='accept' && (!online||!!modeReason||!hasCapacity);
                if(action==='accept'&&modeReason)button.textContent=order.serviceType!==currentWorkMode()?'Different work mode':'Unavailable';
                else if(action==='accept'&&!hasCapacity)button.textContent='Insufficient capacity';
                button.setAttribute('aria-label',`${action==='accept'?'Accept':'Reject'} delivery from ${order.origin} to ${order.destination}`);
                button.addEventListener('click',()=>action==='reject'?openRejectConfirmation(order):change(action,order));actions.append(button);
            } card.append(actions);
            if(modeReason||!hasCapacity)card.append(el('p','available-order-capacity-error',modeReason||'No approved vehicle has enough remaining capacity for this order.'));
            fragment.append(card);
        }
        $('available-orders-list').replaceChildren(fragment);
        $('available-orders-list').hidden=!online;
        $('available-orders-count').textContent=String(pending.length);
        $('available-orders-count').hidden=false;
        $('available-orders-empty').hidden=pending.length>0;
        if(!online){feedback.textContent='';if(acceptDialog.open)acceptDialog.close();}

        $('active-order-empty').hidden=!!active;
        $('active-orders').hidden=!active;
        $('header-availability').textContent=online?'Available':'Unavailable';
        $('availability-state').textContent=online?'Available':'Unavailable';
        $('availability-description').textContent=online?'You are available to receive orders. Choose a vehicle when accepting each order.':'Go available to receive new orders. You will choose a vehicle for each order you accept.';
        available.closest('.availability-panel').classList.toggle('is-unavailable',!online);
        renderHomeActiveOrders(s);
        renderWorkMode();renderSchedule(s);

        if(active) {
            const order=active;
            $('active-order-id').textContent=order.id;
            $('active-order-status').textContent=orderStatuses.get(phase).toUpperCase();
            $('order-current-status').textContent=`Current status: ${orderStatuses.get(phase)}`;
            $('active-order-pickup').textContent=order.pickup;
            $('active-order-origin').textContent=order.pickupPostal?`${order.origin}, ${order.pickupPostal}`:order.origin;
            $('active-order-dropoff').textContent=order.dropoff;
            $('active-order-destination').textContent=order.dropoffPostal?`${order.destination}, ${order.dropoffPostal}`:order.destination;
            $('active-order-client').textContent=order.client;
            $('active-order-vehicle').textContent=order.vehicle;
            $('active-order-service').replaceChildren(serviceBadge(order),el('p','order-timing',timingText(order)));
            $('order-earnings').textContent=euros(order.earnings);
            // WP4: aviso RTO e botão de re-pesagem
            if(order.orderStatus==='rto')$('active-order-status').textContent='ON HOLD (RTO)';
            let rtoBox=$('active-order-rto');
            if(!rtoBox){rtoBox=el('p','available-order-capacity-error');rtoBox.id='active-order-rto';$('open-order-status').before(rtoBox);}
            rtoBox.hidden=order.orderStatus!=='rto';
            rtoBox.textContent=order.orderStatus==='rto'?`Delivery on hold (RTO): do not continue. Waiting for the client to pay ${euros(order.rtoFee)}. ${order.rtoReason}`:'';
            let reweigh=$('open-reweigh');
            if(!reweigh){reweigh=el('button','back-button','Record real weight');reweigh.type='button';reweigh.id='open-reweigh';$('open-order-status').after(reweigh);
                reweigh.addEventListener('click',()=>{const item=selectedOrder(state());if(item)openReweigh(item.order);});}
            reweigh.hidden=!canReweigh(order);
            reweigh.disabled=reweigh.hidden;
            $('open-order-status').disabled=order.orderStatus==='rto';
        }
        renderActiveOrders(s);
        renderIncidentOrders(s);
        renderHistory();
        // Count every active delivery assigned to each vehicle.
        document.querySelectorAll('.fleet-vehicle').forEach(card=>{
            const metric=[...card.querySelectorAll('.vehicle-metrics > div')].find(div=>div.querySelector('dt')?.textContent.trim()==='Current Active Orders');
            if(metric) metric.querySelector('dd').textContent=String(s.activeOrders.filter(item=>item.order.vehicle.includes(card.querySelector('.plate').textContent.trim())).length);
        });
        $('order-tracking').hidden=!active;
        // WP2: se a encomenda selecionada partilha a rota com outras, o mapa mostra todas as paragens
        const routeMates=active&&active.routeId?s.activeOrders.map(item=>item.order).filter(order=>order.routeId===active.routeId).sort((a,b)=>a.stopSequence-b.stopSequence):[];
        const plan=active?(optimizedRoutePlans.get(active.routeId)||active.routePlan):null;
        deliveryRoute.update(!active?null:plan?{...active,routePlan:plan,routeOptimizationError:null,routeStops:plan.stops.map((stop,index)=>({...stop,n:stop.n||index+1}))}:routeMates.length<2?active:{...active,routeStops:[
            ...routeMates.map((order,index)=>({kind:'pickup',n:index+1,order:order.id,address:order.pickup,point:order.pickupCoordinates})),
            ...routeMates.map((order,index)=>({kind:'dropoff',n:index+1,order:order.id,address:order.dropoff,point:order.dropoffCoordinates}))]});
        let combine=$('combine-route-open');
        if(!combine){combine=el('button','back-button combine-route-button','Combine orders into one route');combine.type='button';combine.id='combine-route-open';$('active-orders-list').before(combine);combine.addEventListener('click',openCombineRoute);}
        combine.hidden=s.activeOrders.filter(item=>['assigned','in_transit'].includes(item.order.orderStatus)).length<2;
        if(vehicleDialog.open)renderVehicleChoices();
        if(acceptDialog.open)renderAcceptance();
    }

    window.addEventListener('cms:notification-open',event=>{
        const {target,orderId}=event.detail;
        const current=state();
        if(orderId) {
            const active=current.activeOrders.find(item=>item.order.id===orderId);
            if(active) {current.selectedOrderId=orderId;write(key,current);render();}
            location.hash='orders';
            if(!active) {
                const completed=current.history.find(item=>item.order.id===orderId);
                if(completed)showOrderDetails(completed.order,completed.status);
            }
        } else {
            location.hash=target;
            if(target==='home')requestAnimationFrame(()=>{
                $('available-orders-title').focus({preventScroll:true});$('available-orders-title').scrollIntoView({behavior:'smooth',block:'start'});
            });
        }
    });

    // ---- WP1: encomendas disponíveis lidas da base de dados ----
    // O servidor (orders.php?action=available) só devolve encomendas com estado 'paid' e pagamento aprovado,
    // por isso uma encomenda por pagar nunca aparece aqui.
    const cityOf=(address,fallback)=>{
        const raw=String(address||'').split(',').map(part=>part.trim()).filter(Boolean);
        const hasCountry=/^(?:PRT|PT|Portugal|Portuguese Republic)$/i.test(raw[raw.length-1]||'');
        const parts=raw.filter(part=>!/^(?:PRT|PT|Portugal|Portuguese Republic)$/i.test(part)).map(part=>part.replace(/^\d{4}(?:-\d{3})?\s*/, '').trim()).filter(Boolean);
        if(!parts.length)return fallback;
        // Provider labels include the municipality before the final district and country.
        const municipality=parts[parts.length-2];
        if(hasCountry&&parts.length>=3&&!/^(?:rua|avenida|av\.?|travessa|largo|cal[c\u00e7]ada|estrada|pra[c\u00e7]a|alameda|rotunda|caminho)\b/i.test(municipality))return municipality;
        return parts[parts.length-1];
    };
    function serverOffer(o) {
        const day=String(o.expected_delivery_time||'').slice(0,10);
        const express=o.service_type!=='standard';
        const pickup=o.pickup_at?new Date(String(o.pickup_at).replace(' ','T')):null;
        const delivery=new Date(String(o.expected_delivery_time||'').replace(' ','T'));
        const coords=(lat,lng)=>`${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)}`;
        return {
            requestKey:o.offer_id?`offer-${o.offer_id}`:`order-${o.order_id}`,databaseId:o.order_id,offerId:o.offer_id||null,openToAll:!!o.open_to_all,deadline:o.seconds_left!=null?Date.now()+Number(o.seconds_left)*1000:null,offerDistance:o.offer_distance_km==null?null:Number(o.offer_distance_km),
            createdAt:String(o.created_at||'').replace(' ','T'),paidAt:String(o.paid_at||'').replace(' ','T'),

            client:String(o.client_name||'Client'),
            origin:cityOf(o.pickup_address,'Origin'),destination:cityOf(o.dropoff_address,'Destination'),
            pickup:String(o.pickup_address||coords(o.origin_lat,o.origin_lng)),dropoff:String(o.dropoff_address||coords(o.dest_lat,o.dest_lng)),
            originLat:o.origin_lat,originLng:o.origin_lng,destLat:o.dest_lat,destLng:o.dest_lng,pickupCoordinates:[Number(o.origin_lng??o.origin_long),Number(o.origin_lat)],dropoffCoordinates:[Number(o.dest_lng??o.dest_long),Number(o.dest_lat)],
            vehicle:'Not assigned',cargo:String(o.cargo||'Parcel'),
            distance:o.distance_km==null||o.distance_km===''?null:Number(o.distance_km),
            weight:Number(o.total_weight_kg),volume:Number(o.total_volume_m3),
            earnings:Number(o.courier_amount)+Number(o.rto_courier_amount||0),price:Number(o.price),paid:o.payment_status==='approved',
            serviceType:express?'express':'standard',
            pickupAt:!pickup||Number.isNaN(pickup.getTime())?'':pickup.toISOString(),
            expectedDeliveryAt:Number.isNaN(delivery.getTime())?'':delivery.toISOString(),
            date:day
        };
    }
    let availableLoading=false;
    async function loadAvailableOrders() {
        if(availableLoading)return;availableLoading=true;
        try {
            const response=await fetch('backend/api/orders.php?action=available',{credentials:'same-origin',cache:'no-store'});
            const data=await response.json();
            if(!response.ok||!data.ok)throw new Error(data.error||'Could not load the available orders.');
            const minutes=Number(data.priority_offer_timeout_minutes);
            if(!Number.isSafeInteger(minutes)||minutes<1)throw new Error('Priority acceptance time is unavailable.');
            $('available-orders-empty').textContent=`No delivery proposals right now. When you are the nearest available courier to a paid order, you get it first for ${minutes} ${minutes===1?'minute':'minutes'}; after that time, the order is open to all eligible couriers in the same regime.`;
            const offers=data.orders.map(serverOffer),current=state();
            for(const item of current.activeOrders){
                const offer=offers.find(offer=>offer.databaseId===item.order.databaseId);
                if(offer)Object.assign(item.order,{pickupAt:offer.pickupAt,expectedDeliveryAt:offer.expectedDeliveryAt,paidAt:offer.paidAt});
            }
            write(key,current);write(catalogKey,offers);
            if(feedback.textContent.startsWith('Could not'))feedback.textContent='';
            render();notifyNewOffers();
        } catch(error) {
            feedback.textContent=error.message||'Could not load the available orders. Check that Apache and MySQL are running.';
        } finally {availableLoading=false;}
    }

    const optimizedRoutePlans=new Map();
    let courierOrdersLoading=false;
    async function loadCourierOrders(){
        if(courierOrdersLoading)return;courierOrdersLoading=true;
        try{
            const response=await fetch('backend/api/orders.php?action=courier_mine',{cache:'no-store'}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not load your orders.');
            if(!Array.isArray(data.status_options)||!data.status_options.length)throw Error('Order status list unavailable.');
            const previous=JSON.stringify([...orderStatuses]);
            orderStatuses.clear();
            for(const option of data.status_options)orderStatuses.set(option.code,option.label);
            if(JSON.stringify([...orderStatuses])!==previous)renderStatusChoices();
            const current=state(),active=[],history=[];
            const routePlans=new Map(data.orders.filter(row=>row.route_plan).map(row=>[Number(row.route_id),row.route_plan]));
            optimizedRoutePlans.clear();for(const [id,plan]of routePlans)optimizedRoutePlans.set(id,plan);
            const routeErrors=new Map(data.orders.filter(row=>row.route_optimization_error).map(row=>[Number(row.route_id),row.route_optimization_error]));
            for(const row of data.orders){
                const phase=row.courier_phase||({delivered:'completed',cancelled:'cancelled',in_transit:'in_transit'}[row.order_status])||'initiated';
                const order={...serverOffer(row),id:'ORD-'+row.order_id,vehicleId:String(row.vehicle_id||''),vehicle:[row.vehicle_name,row.license_plate].filter(Boolean).join(' · '),statusUpdatedAt:String(row.status_updated_at||row.created_at).replace(' ','T'),orderStatus:row.order_status,scheduleEligible:row.schedule_eligible===true||Number(row.schedule_eligible)===1,rtoReason:row.rto_reason||'',rtoFee:row.rto_fee!==null?Number(row.rto_fee):null,actualWeight:row.actual_weight_kg!==null?Number(row.actual_weight_kg):null,routePlan:routePlans.has(Number(row.route_id))?{...routePlans.get(Number(row.route_id)),geometry:null}:null,routeOptimizationError:routeErrors.get(Number(row.route_id))||null,routeId:row.route_id?Number(row.route_id):null,stopSequence:Number(row.stop_sequence||1),hasDeliveryCode:!!row.has_delivery_code};
                if(['completed','cancelled'].includes(phase))history.push({order,status:orderStatuses.get(phase),completedAt:order.statusUpdatedAt});
                else active.push({order,phase});
            }
            current.handled=Object.fromEntries(Object.entries(current.handled).filter(([,value])=>value==='rejected'));
            current.activeOrders=active;current.history=history;
            if(!active.some(item=>item.order.id===current.selectedOrderId))current.selectedOrderId=active[0]?.order.id||null;
            write(key,current);render();
        }catch(error){feedback.textContent=error.message;}finally{courierOrdersLoading=false;}
    }
    restoreOrderSession();
    available.checked=false;
    saveCourierSession();
    available.addEventListener('change',()=>{if(available.checked)goAvailable();else goOffline();});
    const notifiedOfferKeys=new Set();
    function notifyNewOffers() {
        if(!isAvailable())return;
        const current=state();
        for(const offer of catalog()) {
            if(current.handled[offer.requestKey]||notifiedOfferKeys.has(offer.requestKey))continue;
            notifiedOfferKeys.add(offer.requestKey);
            notify({type:'order',title:'New delivery offer',message:`${offer.origin} \u2192 ${offer.destination} | ${serviceName(offer)} | ${euros(offer.earnings)} | ${offer.offerId?'priority proposal: check the acceptance countdown':'open to all couriers'}`,target:'home'});
        }
    }
    window.addEventListener('cms:fleet-updated',render);
    window.addEventListener('cms:orders-updated',()=>{render();notifyNewOffers();});
    window.addEventListener('pageshow',render);
    render();
    notifyNewOffers();
    loadWorkPreference();
    setInterval(maybePromptWorkMode,30000);
    // O staff pode mudar o regime do mês: a página do estafeta acompanha a mudança sem recarregar
    setInterval(async()=>{
        if(document.hidden||!preferenceReady)return;
        try{
            const response=await fetch('backend/api/work_preference.php',{cache:'no-store'}),data=await response.json();
            const mode=response.ok&&data.ok?data.preference?.regime_type||null:workPreference;
            if(mode&&mode!==workPreference){
                workPreference=mode;saveCourierSession();render();
                notify({type:'status',title:'Work mode changed',message:`TrustPort staff changed your work mode for this month to ${mode==='express'?'Express':'Standard'}.`,target:'home'});
            }
        }catch{}
    },10000);
    loadAvailableOrders();loadCourierOrders();
    setInterval(()=>{if(!document.hidden){loadAvailableOrders();loadCourierOrders();}},5000);   // novas encomendas pagas aparecem sem recarregar a página
    // Countdown uses the server deadline; at zero, refresh the priority window / open pool.
    function offerCountdownText(deadline){const seconds=Math.max(0,Math.ceil((deadline-Date.now())/1000));return seconds>0?`Priority proposal \u00b7 respond within ${Math.floor(seconds/60)}:${String(seconds%60).padStart(2,'0')}`:'Priority time ended \u00b7 now open to eligible couriers';}
    setInterval(()=>{
        let expired=false;
        document.querySelectorAll('.offer-countdown[data-deadline]').forEach(node=>{
            const left=Number(node.dataset.deadline)-Date.now();
            node.textContent=offerCountdownText(Number(node.dataset.deadline));node.classList.toggle('is-urgent',left<=60000);
            if(left<=0){expired=true;node.closest('.available-order')?.querySelectorAll('.accept-order').forEach(button=>{button.disabled=true;});}
        });
        if(expired&&!document.hidden)loadAvailableOrders();
    },1000);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden){render();maybePromptWorkMode();}});
    window.addEventListener('focus',()=>{loadCourierOrders();loadAvailableOrders();render();maybePromptWorkMode();});
})();


(() => {
    'use strict';
    const views = [...document.querySelectorAll('[data-courier-view]')];
    const names = new Set(views.map(view => view.dataset.courierView));
    function navigate(moveFocus = false) {
        const hash = location.hash.slice(1) || 'home';
        const name = hash.startsWith('order-') ? 'orders' : hash;
        if (!names.has(name)) return;
        views.forEach(view => { view.hidden = view.dataset.courierView !== name; });
        document.querySelectorAll('.navbar a').forEach(link => {
            const target = new URL(link.href, location.href);
            if (target.pathname === location.pathname && (target.hash.slice(1) || 'home') === name) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
        document.querySelectorAll('.nav-dropdown').forEach(menu => { menu.open = false; });
        const view = views.find(item => !item.hidden);
        const heading = view.querySelector('h1, h2');
        document.title = `${heading.textContent.trim().replace(/\s+/g, ' ')} | CMS`;
        document.body.classList.toggle('orders-view',name==='orders');
        if (moveFocus) {
            heading.tabIndex = -1;
            heading.focus({preventScroll: true});
            const destination = document.getElementById(hash);
            if (hash.startsWith('order-') && destination) destination.scrollIntoView();
            else window.scrollTo({top: 0});
        }
    }
    window.addEventListener('hashchange', () => navigate(true));
    navigate();
})();

// Statistics come from the courier's completed deliveries in the database.
(() => {
    'use strict';
    const root=document.querySelector('[data-courier-view="statistics"]');
    const host=document.getElementById('statistics-chart');
    const periodButtons=[...root.querySelectorAll('[data-statistics-period]')];
    const periods={
        '7D':{days:7,scale:.23,points:7},'30D':{days:30,scale:1,points:30},
        '3M':{days:90,scale:3,points:13},'6M':{days:180,scale:6,points:6},
        '1Y':{days:365,scale:12.2,points:12},'ALL':{days:540,scale:18,points:18}
    };
    let deliveries=[],loading=false,ratingSummary={average_rating:0,rating_count:0};
    const number=new Intl.NumberFormat('en-GB',{maximumFractionDigits:0});
    const money=new Intl.NumberFormat('en-GB',{style:'currency',currency:'EUR',maximumFractionDigits:0});
    let period='30D';
    const set=(id,text)=>{document.getElementById(id).textContent=text;};
    const svgNode=(tag,attributes={},text)=>{
        const node=document.createElementNS('http://www.w3.org/2000/svg',tag);
        for(const [key,value]of Object.entries(attributes))node.setAttribute(key,String(value));
        if(text!==undefined)node.textContent=text;
        return node;
    };
    const dayMs=86400000;
    // Period window: fixed lengths, and ALL starts at the first delivery (at least 30 days).
    function windowFor() {
        const end=new Date();end.setHours(23,59,59,999);
        let config=periods[period];
        if(period==='ALL') {
            const first=deliveries.length?new Date(deliveries[0].delivered_at):end;
            const days=Math.max(30,Math.ceil((end-first)/dayMs)+1);
            config={days,points:days<=31?days:days<=120?Math.ceil(days/7):Math.max(2,Math.ceil(days/30))};
        }
        const start=new Date(end.getTime()-config.days*dayMs+1);
        return {config,start,end};
    }
    function values() {
        const {start,end}=windowFor();
        const rows=deliveries.filter(item=>{const at=new Date(item.delivered_at);return at>=start&&at<=end;});
        const vehicles=new Map();
        for(const item of rows) if(item.vehicle_id!==null) {
            const entry=vehicles.get(item.vehicle_id)||{name:item.vehicle||'Vehicle',trips:0};
            entry.trips++;vehicles.set(item.vehicle_id,entry);
        }
        const top=[...vehicles.values()].sort((a,b)=>b.trips-a.trips)[0]||null;
        return {
            rows,trips:rows.length,
            earnings:Math.round(rows.reduce((sum,item)=>sum+item.earnings,0)*100)/100,
            distance:rows.reduce((sum,item)=>sum+item.distance_km,0),
            vehicle:top,ratings:ratingSummary.rating_count,
            rating:ratingSummary.rating_count>0?ratingSummary.average_rating:null
        };
    }
    // Earnings per bucket (day, week or month, depending on the period).
    function earningsSeries(rows,start,config) {
        const series=Array(config.points).fill(0),size=config.days*dayMs/config.points;
        for(const item of rows) {
            const index=Math.min(config.points-1,Math.floor((new Date(item.delivered_at)-start)/size));
            if(index>=0)series[index]+=item.earnings;
        }
        return series.map(value=>Math.round(value*100)/100);
    }
    function renderChart() {
        const {config,start}=windowFor(),totals=values(),series=earningsSeries(totals.rows,start,config);
        const width=Math.max(240,Math.round(host.getBoundingClientRect().width||900));
        const height=width<500?260:320,left=58,right=16,top=18,bottom=height-40;
        const maximum=Math.max(...series),power=10**Math.floor(Math.log10(Math.max(1,maximum/4)));
        const step=[1,2,5,10].find(value=>value*power>=maximum/4)*power,ceiling=step*4;
        const label=value=>money.format(value);
        const svg=svgNode('svg',{viewBox:`0 0 ${width} ${height}`,role:'img','aria-labelledby':'statistics-svg-title statistics-svg-description'});
        const dateLabel=date=>new Intl.DateTimeFormat('en-GB',config.days>180?{month:'short',year:'2-digit'}:{day:'numeric',month:'short'}).format(date);
        svg.append(svgNode('title',{id:'statistics-svg-title'},'Earnings over time'),svgNode('desc',{id:'statistics-svg-description'},`Earnings across ${config.days} days. Total ${money.format(totals.earnings)}. Use the arrow keys to explore earnings for each point.`));
        for(let tick=0;tick<=4;tick++) {
            const y=bottom-(bottom-top)*tick/4;
            svg.append(svgNode('line',{x1:left,y1:y,x2:width-right,y2:y,class:'statistics-grid-line'}),svgNode('text',{x:left-12,y:y+4,'text-anchor':'end'},label(tick*step)));
        }
        const points=series.map((value,index)=>({x:left+(width-left-right)*index/(series.length-1),y:bottom-(bottom-top)*value/ceiling}));
        let path=`M${points[0].x},${points[0].y}`;
        for(let i=1;i<points.length;i++) {
            const mid=(points[i-1].x+points[i].x)/2;
            path+=` C${mid},${points[i-1].y} ${mid},${points[i].y} ${points[i].x},${points[i].y}`;
        }
        const average=totals.earnings/series.length;
        const averageY=bottom-(bottom-top)*average/ceiling;
        const defs=svgNode('defs'),gradient=svgNode('linearGradient',{id:'statistics-area-gradient',x1:0,y1:0,x2:0,y2:1});
        gradient.append(svgNode('stop',{offset:'0%','stop-color':'#b9e6d2','stop-opacity':.3}),svgNode('stop',{offset:'100%','stop-color':'#b9e6d2','stop-opacity':0}));defs.append(gradient);svg.append(defs);
        const last=points[points.length-1];
        svg.append(svgNode('path',{d:`${path} L${last.x},${bottom} L${points[0].x},${bottom} Z`,class:'statistics-chart-area'}),svgNode('line',{x1:left,y1:averageY,x2:width-right,y2:averageY,class:'statistics-average-line'}),svgNode('path',{d:path,class:'statistics-chart-line'}));
        points.forEach(point=>svg.append(svgNode('circle',{cx:point.x,cy:point.y,r:width<500?2:3,class:'statistics-data-point'})));
        const crosshair=svgNode('line',{y1:top,y2:bottom,class:'statistics-chart-crosshair'});
        const marker=svgNode('circle',{r:6,class:'statistics-selected-point'});
        svg.append(crosshair,marker);
        const formatValue=value=>money.format(value);
        const interval=period==='7D'||period==='30D'?'Daily':period==='3M'?'Weekly':'Monthly';
        const dates=series.map((_,index)=>{const date=new Date(start);date.setDate(start.getDate()+Math.round((config.days-1)*index/(series.length-1)));return date;});
        const fullDate=date=>new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'short',year:'numeric'}).format(date);
        let selected=series.length-1;
        const selectPoint=index=>{
            selected=Math.max(0,Math.min(series.length-1,index));const point=points[selected];
            crosshair.setAttribute('x1',point.x);crosshair.setAttribute('x2',point.x);marker.setAttribute('cx',point.x);marker.setAttribute('cy',point.y);
            set('statistics-point-date',`${interval==='Daily'?'':interval==='Weekly'?'Week ending ':'Month ending '}${fullDate(dates[selected])}`);
            set('statistics-point-value',formatValue(series[selected]));
        };
        const hitArea=svgNode('rect',{x:left,y:top,width:width-left-right,height:bottom-top,fill:'transparent',class:'statistics-chart-hit-area'});
        const selectAt=event=>{const rect=svg.getBoundingClientRect();const x=(event.clientX-rect.left)*width/rect.width;selectPoint(Math.round((x-left)/(width-left-right)*(series.length-1)));};
        hitArea.addEventListener('pointermove',event=>{if(event.pointerType!=='touch')selectAt(event);});
        hitArea.addEventListener('pointerdown',selectAt);svg.append(hitArea);
        const panel=document.getElementById('statistics-chart-panel');
        panel.onkeydown=event=>{if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;event.preventDefault();selectPoint(event.key==='Home'?0:event.key==='End'?series.length-1:selected+(event.key==='ArrowRight'?1:-1));};
        selectPoint(selected);
        set('statistics-chart-total',formatValue(totals.earnings));
        set('statistics-chart-series-label',`${interval} earnings`);
        const tickCount=width<500?3:5;
        for(let i=0;i<tickCount;i++) {
            const index=Math.round((series.length-1)*i/(tickCount-1));
            const date=new Date(start);date.setDate(start.getDate()+Math.round((config.days-1)*index/(series.length-1)));
            svg.append(svgNode('text',{x:points[index].x,y:height-10,'text-anchor':i===0?'start':i===tickCount-1?'end':'middle'},dateLabel(date)));
        }
        host.replaceChildren(svg);
    }
    function renderStatistics() {
        const total=values(),precise=new Intl.NumberFormat('en-GB',{style:'currency',currency:'EUR',minimumFractionDigits:2,maximumFractionDigits:2});
        set('statistics-trips',number.format(total.trips));set('statistics-earnings',precise.format(total.earnings));set('statistics-distance',number.format(total.distance));
        set('statistics-earnings-per-km',total.distance>0?precise.format(total.earnings/total.distance):'—');
        set('statistics-vehicle-name',total.vehicle?total.vehicle.name:'No deliveries yet');set('statistics-vehicle-trips',number.format(total.vehicle?total.vehicle.trips:0));
        set('statistics-overview-rating',total.rating===null?'\u2014':total.rating.toFixed(1));
        set('statistics-rating-value',total.rating===null?'—':total.rating.toFixed(1));set('statistics-rating-count',number.format(total.ratings));
        document.getElementById('statistics-stars-fill').style.clipPath=`inset(0 ${total.rating===null?100:100-total.rating/5*100}% 0 0)`;
        periodButtons.forEach(button=>button.setAttribute('aria-pressed',String(button.dataset.statisticsPeriod===period)));
        renderChart();
    }
    async function loadStatistics() {
        if(loading)return;loading=true;
        try {
            const response=await fetch('backend/api/orders.php?action=courier_stats',{cache:'no-store'}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not load your statistics.');
            deliveries=Array.isArray(data.deliveries)?data.deliveries:[];
            ratingSummary={average_rating:Number(data.rating_summary?.average_rating)||0,rating_count:Number(data.rating_summary?.rating_count)||0};
        } catch(error) {
            console.error(error);
        } finally {
            loading=false;renderStatistics();
        }
    }
    periodButtons.forEach(button=>button.addEventListener('click',()=>{period=button.dataset.statisticsPeriod;renderStatistics();}));
    window.addEventListener('hashchange',()=>{if(location.hash.includes('statistics'))loadStatistics();});
    window.addEventListener('focus',()=>{if(!root.hidden)loadStatistics();});
    document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!root.hidden)loadStatistics();});
    if(window.ResizeObserver)new ResizeObserver(()=>{if(!root.hidden)renderChart();}).observe(host);
    window.addEventListener('hashchange',()=>requestAnimationFrame(()=>{if(!root.hidden)renderChart();}));
    window.addEventListener('resize',()=>{if(!root.hidden)renderChart();});
    renderStatistics();
    loadStatistics();
})();

// Match the registration form's inline validation on the profile and accident forms.
(() => {
    const forms = new Set(['profile-edit-form', 'incident-form']);
    let firstInvalid = null;
    function message(field) {
        if (field.required && !field.value.trim()) return 'This field is required.';
        if (field.validity.typeMismatch) return 'Enter a valid email address.';
        if (field.validity.patternMismatch) return 'Complete this field using the indicated format.';
        return field.validationMessage;
    }
    function show(field, text) {
        const id = `${field.id}-error`;
        let error = document.getElementById(id);
        if (!error) {
            error = document.createElement('p');
            error.id = id;
            error.className = 'field-error';
            error.setAttribute('aria-live', 'polite');
            (field.closest('.form-group') || field.parentElement).append(error);
        }
        const descriptions = new Set((field.getAttribute('aria-describedby') || '').split(' ').filter(Boolean));
        descriptions.add(id);
        field.setAttribute('aria-describedby', [...descriptions].join(' '));
        field.setAttribute('aria-invalid', String(Boolean(text)));
        error.textContent = text;
    }
    document.addEventListener('invalid', event => {
        const field = event.target;
        if (!forms.has(field.form?.id)) return;
        event.preventDefault();
        show(field, message(field));
        if (!firstInvalid) {
            firstInvalid = field;
            queueMicrotask(() => { firstInvalid.focus(); firstInvalid = null; });
        }
    }, true);
    function update(event) {
        const field = event.target;
        if (!forms.has(field.form?.id) || field.getAttribute('aria-invalid') !== 'true') return;
        field.setCustomValidity('');
        show(field, message(field));
    }
    document.addEventListener('input', update);
    document.addEventListener('change', update);
})();

})();
