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

document.documentElement.style.visibility = 'hidden';
fetch('backend/api/auth.php?action=me')
  .then(response => response.json())
  .then(data => {
    if (!data.ok || data.user.role !== 'company') {
      window.location.replace('Login_Company_HTML.html');
      return;
    }
    document.documentElement.style.visibility = '';
  })
  .catch(() => window.location.replace('Login_Company_HTML.html'));

// Sprint 2: o logout termina também a sessão no servidor
document.addEventListener('click', async event => {
  const logout = event.target.closest('.account-panel a[href="menu_login.html"]');
  if (!logout) return;
  event.preventDefault();
  try { await fetch('backend/api/auth.php?action=logout', { method: 'POST' }); } catch {}
  window.location.href = 'menu_login.html';
});
(() => {
    'use strict';

    const $=id=>document.getElementById(id);
    const addDays=(date,days)=>new Date(date.getTime()+days*86400000);
    const addMinutes=(date,minutes)=>new Date(date.getTime()+minutes*60000);
    const isoDate=date=>date.toISOString().slice(0,10);
    const now=new Date();
    const dateFormat=new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',year:'numeric'});
    const dateTimeFormat=new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'});
    const esc=value=>String(value??'').replace(/[&<>'"]/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[char]));

    const company={companyName:'',companyId:''};
    document.querySelectorAll('[data-company-name]').forEach(node=>node.textContent=company.companyName);
    document.querySelectorAll('[data-company-id]').forEach(node=>node.textContent=company.companyId);
    document.querySelectorAll('[data-company-initials]').forEach(node=>node.textContent=company.companyName.split(/\s+/).map(word=>word[0]).slice(0,2).join('').toUpperCase());

    const profileDialog=document.createElement('dialog');profileDialog.className='company-dialog';profileDialog.id='company-profile-editor';
    const profileForm=document.createElement('form');profileForm.id='company-profile-form';
    const profileTitle=document.createElement('h2');profileTitle.textContent='Company Profile';
    const profileGrid=document.createElement('div');profileGrid.className='form-grid';profileForm.append(profileTitle,profileGrid);
    addProfileFields(profileForm,[['name','Company name'],['manager_name','Company manager'],['email','Email','email'],['phone','Phone'],['nif','NIF'],['address','Address'],['postal_code','Postal code'],['city','City'],['iban','IBAN'],['current_password','Current password','password'],['new_password','New password','password'],['confirm_password','Confirm password','password']]);
    const profileFeedback=document.createElement('p');profileFeedback.setAttribute('role','status');
    const actions=document.createElement('div');actions.className='dialog-actions';
    const cancel=document.createElement('button');cancel.type='button';cancel.className='back-button';cancel.textContent='Close';cancel.addEventListener('click',()=>profileDialog.close());
    const save=document.createElement('button');save.type='submit';save.className='next-button';save.textContent='Save Changes';actions.append(cancel,save);profileForm.append(profileFeedback,actions);profileDialog.append(profileForm);document.body.append(profileDialog);
    for(const key of ['name','email','phone','nif','address'])profileForm.elements.namedItem(key).required=true;
    function applyCompanyProfile(profile){
        company.companyName=profile.name;company.companyId=profile.code;fillProfileExtras(profileForm,profile);
        document.querySelectorAll('[data-company-name]').forEach(node=>node.textContent=profile.name);
        document.querySelectorAll('[data-company-id]').forEach(node=>node.textContent=profile.code);
        document.querySelectorAll('[data-company-initials]').forEach(node=>node.textContent=profile.name.split(/\s+/).map(word=>word[0]).slice(0,2).join('').toUpperCase());
    }
    async function loadCompanyProfile(){try{const data=await profileRequest('me');applyCompanyProfile(data.profile);}catch(error){profileFeedback.textContent=error.message;}}
    const profileLink=document.createElement('a');profileLink.href='#company-profile';profileLink.textContent='My Profile';
    profileLink.addEventListener('click',async event=>{event.preventDefault();profileFeedback.textContent='';save.disabled=true;profileDialog.showModal();await loadCompanyProfile();save.disabled=false;});
    document.querySelector('.account-panel').prepend(profileLink);
    profileForm.addEventListener('submit',async event=>{event.preventDefault();if(!profileForm.reportValidity())return;save.disabled=true;profileFeedback.textContent='';try{const data=await profileRequest('update',profileExtraData(profileForm));applyCompanyProfile(data.profile);profileFeedback.textContent='Profile saved to the database.';}catch(error){profileFeedback.textContent=error.message;}finally{save.disabled=false;}});
    setupAccountClosure(profileDialog,'company');
    loadCompanyProfile();

    const vehicles=[],reviewVehicles=[],couriers=[],liveOrders=[],history=[];
    const knownVehicles=new Map(),knownCouriers=new Map();
    let fleetLoading=false,removalPending=false,fleetSignature=null,fleetReloadRequested=false;
    const fleetFeedback=document.createElement('p');fleetFeedback.setAttribute('role','status');fleetFeedback.hidden=true;
    document.querySelector('main').prepend(fleetFeedback);
    async function refreshCompanyFleet(force=false){
        if(fleetLoading){if(force===true)fleetReloadRequested=true;return;}
        if(removalPending&&force!==true)return;fleetLoading=true;
        try{
            const response=await fetch('backend/api/company.php?action=directory',{cache:'no-store'}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not load your company fleet.');
            const signature=JSON.stringify(data);if(signature===fleetSignature){fleetFeedback.hidden=true;return;}
            const allVehicles=data.vehicles.map(row=>({id:'VEH-'+row.vehicle_id,dbId:Number(row.vehicle_id),type:row.type_name,brand:row.brand||'',model:row.model||'',plate:row.license_plate,year:row.year||'',color:row.color||'',fuel:row.fuel_type||'',status:row.approval_status==='pending'?'pending':row.operational_status==='in_use'?'in_use':row.operational_status==='maintenance'?'blocked':'parked',courierId:null,orderId:null,approval:row.approval_status,removed:!!row.deleted_at||['inactive','blocked'].includes(row.operational_status)||row.approval_status==='rejected',docs:[{name:'Registration certificate',expiry:null,onFile:!!row.registration_doc},{name:'Inspection certificate',expiry:row.inspection_expiry_date,onFile:!!row.inspection_expiry_doc},{name:'Insurance certificate',expiry:row.insurance_expiry_date,onFile:!!row.insurance_expiry_doc}]}));
            const allCouriers=data.couriers.map(row=>({id:'COU-'+row.courier_id,dbId:Number(row.courier_id),name:row.name,email:row.email,phone:row.phone,status:Number(row.is_available)?'available':'offline',mode:row.regime_type||'Not selected',vehicleId:null,orderId:null,rating:row.rating===null?null:Number(row.rating),deliveries:Number(row.deliveries),removed:!!row.closed_at||!!row.removed_at||row.approval_status!=='approved'}));
            knownVehicles.clear();knownCouriers.clear();for(const item of allVehicles)knownVehicles.set(item.id,item);for(const person of allCouriers)knownCouriers.set(person.id,person);
            const active=[],past=[];
            for(const row of data.orders){
                const order={id:'ORD-'+row.order_id,client:row.client_name,origin:row.pickup_address,destination:row.dropoff_address,courierId:'COU-'+row.courier_id,vehicleId:row.vehicle_id?'VEH-'+row.vehicle_id:null,service:row.service_type,status:row.courier_phase||row.order_status,expectedAt:new Date(String(row.expected_delivery_time).replace(' ','T')),date:new Date(String(row.created_at).replace(' ','T')),distance:Number(row.distance_km),cargo:row.cargo||'',cancellation:row.notes||''};
                if(['assigned','in_transit','failed','rto'].includes(row.order_status)&&['initiated','in_progress'].includes(row.route_status)){
                    active.push(order);const person=knownCouriers.get(order.courierId),item=knownVehicles.get(order.vehicleId);
                    if(person){person.status='on_delivery';person.vehicleId=order.vehicleId;person.orderId=order.id;}
                    if(item){item.status='in_use';item.courierId=order.courierId;item.orderId=order.id;}
                }else past.push(order);
            }
            reviewVehicles.splice(0,reviewVehicles.length,...allVehicles.filter(item=>['pending','rejected'].includes(item.approval)&&!data.vehicles.find(row=>Number(row.vehicle_id)===item.dbId)?.deleted_at&&!data.vehicles.find(row=>Number(row.vehicle_id)===item.dbId)?.blocked_at).map(item=>({...item,status:item.approval})));
            vehicles.splice(0,vehicles.length,...allVehicles.filter(item=>!item.removed&&data.active_vehicle_ids.includes(item.dbId)));couriers.splice(0,couriers.length,...allCouriers.filter(person=>!person.removed&&data.active_courier_ids.includes(person.dbId)));liveOrders.splice(0,liveOrders.length,...active);history.splice(0,history.length,...past);
            for(const id of ['history-vehicle-filter','history-courier-filter']){const select=$(id);select.dataset.previous=select.value;select.options.length=1;}
            populateHistoryFilters();for(const id of ['history-vehicle-filter','history-courier-filter']){const select=$(id);if(Array.from(select.options).some(option=>option.value===select.dataset.previous))select.value=select.dataset.previous;}
            renderOperationalSummary();renderWarnings();renderOverviewOperations();renderFleet();renderOperations();renderHistory();renderCouriers();
            if(fleetSignature===null){notifications=warnings().map(({vehicle:item,doc,state},index)=>({id:index+1,title:state.level==='expired'?'Document expired':'Document expiring soon',message:item.plate+': '+doc.name+' - '+state.label,vehicleId:item.id}));renderNotifications();}
            fleetSignature=signature;fleetFeedback.hidden=true;
        }catch(error){fleetFeedback.textContent=error.message;fleetFeedback.hidden=false;}finally{fleetLoading=false;if(fleetReloadRequested){fleetReloadRequested=false;refreshCompanyFleet(true);}}
    }
    async function removeCompanyMember(kind,id,button){
        if(removalPending)return;
        const item=(kind==='vehicle'?vehicles:couriers).find(row=>row.dbId===Number(id));if(!item)return;
        const name=kind==='vehicle'?item.plate:item.name;
        if(!window.confirm('Remove '+name+'? This will deactivate the '+kind+' and preserve its history.'))return;
        const reason=window.prompt('Reason for removal:','Removed by company manager');if(reason===null)return;
        if(!reason.trim()){window.alert('Please provide a reason for removal.');return;}
        removalPending=true;button.disabled=true;
        try{const response=await fetch('backend/api/company.php?action=remove_'+kind,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:Number(id),reason:reason.trim()})}),result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not remove this '+kind+'.');fleetSignature=null;await refreshCompanyFleet(true);}
        catch(error){window.alert(error.message);}finally{removalPending=false;button.disabled=false;}
    }

    const vehicle=id=>knownVehicles.get(id)||{id:id||'',brand:'',model:'',plate:'Not assigned'};
    const courier=id=>knownCouriers.get(id)||{id:id||'',name:'Not assigned'};
    const liveOrder=id=>liveOrders.find(item=>item.id===id);
    const statusLabel=value=>({rejected:'Rejected',in_use:'In use',parked:'Parked',pending:'Pending approval',on_delivery:'On delivery',available:'Available',offline:'Offline',in_transit:'In transit',picked_up:'Picked up',delivery_day:'Delivery day',completed:'Completed',cancelled:'Cancelled'}[value]||value);
    const statusClass=value=>`status-${value.replaceAll('_','-')}`;

    function documentState(doc) {
        if(!doc.expiry&&doc.onFile)return {level:'valid',label:'On file',days:null};
        if(!doc.expiry)return doc.note==='Not required'?{level:'valid',label:'Not required',days:null}:{level:'pending',label:'Pending review',days:null};
        const days=Math.ceil((new Date(`${doc.expiry}T23:59:59`).getTime()-Date.now())/86400000);
        if(days<0)return {level:'expired',label:`Expired ${Math.abs(days)} day${Math.abs(days)===1?'':'s'} ago`,days};
        if(days<=30)return {level:'warning',label:`Expires in ${days} day${days===1?'':'s'}`,days};
        return {level:'valid',label:`Valid until ${dateFormat.format(new Date(`${doc.expiry}T12:00:00`))}`,days};
    }
    function documentHealth(item) {
        if(item.approval==='pending')return {level:'pending',label:'Pending review'};
        const states=item.docs.map(documentState);
        if(states.some(state=>state.level==='expired'))return {level:'expired',label:'Expired document'};
        if(states.some(state=>state.level==='warning'))return {level:'warning',label:'Expiring soon'};
        return {level:'valid',label:'All valid'};
    }
    function renderOperationalSummary() {
        $('overview-vehicle-count').textContent=vehicles.length;
        $('overview-courier-count').textContent=couriers.length;
        $('overview-vehicle-list').innerHTML=vehicles.map(item=>{const person=courier(item.courierId);return `<li class="overview-list-row"><div class="overview-list-primary"><span class="overview-list-icon" aria-hidden="true">${item.type==='Motorcycle'?'MC':'VAN'}</span><div><strong>${esc(item.brand)} ${esc(item.model)}</strong><small>${esc(item.plate)} · ${esc(item.id)}</small></div></div><span class="overview-list-detail"><small>Status</small><span class="company-status-pill ${statusClass(item.status)}">${esc(statusLabel(item.status))}</span></span><span class="overview-list-detail"><small>Assigned courier</small><strong>${person?esc(person.name):'Not assigned'}</strong><button class="table-action" type="button" data-remove-vehicle="${item.dbId}">Remove Vehicle</button></span></li>`;}).join('');
        $('overview-courier-list').innerHTML=couriers.map(person=>{const initials=person.name.split(/\s+/).map(part=>part[0]).slice(0,2).join('');return `<li class="overview-list-row"><div class="overview-list-primary"><span class="overview-list-icon" aria-hidden="true">${esc(initials)}</span><div><strong>${esc(person.name)}</strong><small>${esc(person.id)}</small></div></div><span class="overview-list-detail"><small>Status</small><span class="company-status-pill ${statusClass(person.status)}">${esc(statusLabel(person.status))}</span></span><span class="overview-list-detail"><small>Work mode</small><span class="work-mode-pill work-mode-${esc(person.mode)}">${esc(person.mode)}</span><button class="table-action" type="button" data-remove-courier="${person.dbId}">Remove Courier</button></span></li>`;}).join('');
        $('company-current-date').dateTime=isoDate(now);
        $('company-current-date').textContent=dateFormat.format(now);
    }

    function warnings() {
        return vehicles.flatMap(item=>item.docs.map(doc=>({vehicle:item,doc,state:documentState(doc)}))).filter(item=>['warning','expired'].includes(item.state.level)).sort((a,b)=>(a.state.days??999)-(b.state.days??999));
    }
    function renderWarnings() {
        const rows=warnings();
        $('document-warning-list').innerHTML=rows.length?rows.map(({vehicle:item,doc,state})=>`<article class="document-warning${state.level==='expired'?' is-expired':''}"><div><strong>${esc(item.brand)} ${esc(item.model)}</strong><small>${esc(item.plate)} · ${esc(item.id)}</small></div><div><strong>${esc(doc.name)}</strong><small>${doc.expiry?`Expiry date: ${esc(dateFormat.format(new Date(`${doc.expiry}T12:00:00`)))}`:'No expiry date'}</small></div><span class="company-status-pill status-${state.level}">${esc(state.label)}</span></article>`).join(''):'<div class="company-empty-state"><strong>All documents are valid</strong><span>No vehicle documents require attention.</span></div>';
    }

    function renderOverviewOperations() {
        $('overview-live-orders').innerHTML=liveOrders.map(order=>{const person=courier(order.courierId),item=vehicle(order.vehicleId);return `<article class="overview-live-card"><p class="company-eyebrow">${esc(order.service)} · ${esc(order.id)}</p><h3>${esc(order.origin)} → ${esc(order.destination)}</h3><p>${esc(person.name)} · ${esc(item.plate)}</p></article>`;}).join('');
    }

    function fleetRows() {
        const query=$('fleet-search').value.trim().toLowerCase(),status=$('fleet-status-filter').value,docs=$('fleet-document-filter').value;
        return [...vehicles,...reviewVehicles.filter(item=>!vehicles.some(active=>active.dbId===item.dbId))].filter(item=>{
            const person=courier(item.courierId),health=documentHealth(item);
            const haystack=`${item.id} ${item.brand} ${item.model} ${item.plate} ${person?.name||''}`.toLowerCase();
            return (!query||haystack.includes(query))&&(status==='all'||item.status===status)&&(docs==='all'||(docs==='attention'&&['warning','expired'].includes(health.level))||(docs==='valid'&&health.level==='valid'));
        });
    }
    function renderFleet() {
        const rows=fleetRows();
        $('fleet-table-body').innerHTML=rows.map(item=>{const person=courier(item.courierId),health=documentHealth(item);return `<tr><td><strong>${esc(item.brand)} ${esc(item.model)}</strong><small>${esc(item.plate)} · ${esc(item.type)}</small></td><td><span class="company-status-pill ${statusClass(item.status)}">${esc(statusLabel(item.status))}</span></td><td>${person?`<strong>${esc(person.name)}</strong><small>${esc(person.id)}</small>`:'<span>—</span>'}</td><td><span class="document-health is-${health.level}"><i class="document-health-dot"></i>${esc(health.label)}</span></td><td>${item.orderId?`<strong>${esc(item.orderId)}</strong><small>${esc(liveOrder(item.orderId)?.destination||'')}</small>`:'—'}</td><td>${item.approval==='rejected'?`<button class="table-action" type="button" data-resubmit-vehicle="${item.dbId}">Resubmit Vehicle</button>`:item.approval==='pending'?'':`<button class="table-action" type="button" data-vehicle-details="${esc(item.id)}">View details</button> <button class="table-action" type="button" data-remove-vehicle="${item.dbId}">Remove Vehicle</button>`}</td></tr>`;}).join('');
        $('fleet-empty').hidden=rows.length>0;
    }

    function renderOperations() {
        const service=$('operations-filter').value;
        const rows=liveOrders.filter(order=>service==='all'||order.service===service);
        $('live-operations-list').innerHTML=rows.map(order=>{const person=courier(order.courierId),item=vehicle(order.vehicleId);return `<article class="live-operation-card"><div><div class="operation-card-heading"><div><p class="company-eyebrow">${esc(order.service)} order</p><h2>${esc(order.id)}</h2></div><span class="company-status-pill status-in-use">${esc(statusLabel(order.status))}</span></div><div class="operation-route"><div class="operation-route-line"><span></span></div><div class="operation-route-points"><div><small>Pickup</small><strong>${esc(order.origin)}</strong></div><div><small>Destination</small><strong>${esc(order.destination)}</strong></div></div></div></div><div><div class="operation-meta"><div><span>Courier</span><strong>${esc(person.name)}</strong></div><div><span>Vehicle</span><strong>${esc(item.brand)} ${esc(item.model)} · ${esc(item.plate)}</strong></div><div><span>Expected delivery</span><strong>${esc(dateTimeFormat.format(order.expectedAt))}</strong></div><div><span>Distance</span><strong>${order.distance.toLocaleString('en-GB')} km</strong></div></div><button class="table-action" type="button" data-order-details="${esc(order.id)}">View order details →</button></div></article>`;}).join('');
    }

    function populateHistoryFilters() {
        $('history-vehicle-filter').insertAdjacentHTML('beforeend',vehicles.map(item=>`<option value="${esc(item.id)}">${esc(item.plate)} · ${esc(item.brand)} ${esc(item.model)}</option>`).join(''));
        $('history-courier-filter').insertAdjacentHTML('beforeend',couriers.map(item=>`<option value="${esc(item.id)}">${esc(item.name)}</option>`).join(''));
    }
    function historyRows() {
        const query=$('history-search').value.trim().toLowerCase(),vehicleId=$('history-vehicle-filter').value,courierId=$('history-courier-filter').value,status=$('history-status-filter').value;
        return history.filter(order=>{const person=courier(order.courierId),item=vehicle(order.vehicleId),haystack=`${order.id} ${order.client} ${order.origin} ${order.destination} ${person.name} ${item.plate}`.toLowerCase();return(!query||haystack.includes(query))&&(vehicleId==='all'||order.vehicleId===vehicleId)&&(courierId==='all'||order.courierId===courierId)&&(status==='all'||order.status===status);});
    }
    function renderHistory() {
        const rows=historyRows();
        $('company-history-body').innerHTML=rows.map(order=>{const person=courier(order.courierId),item=vehicle(order.vehicleId);return `<tr><td><strong>${esc(order.id)}</strong><small>${esc(order.client)}</small></td><td><strong>${esc(order.origin)} → ${esc(order.destination)}</strong></td><td>${esc(person.name)}</td><td><strong>${esc(item.plate)}</strong><small>${esc(item.brand)} ${esc(item.model)}</small></td><td><span class="company-status-pill ${order.service==='express'?'status-warning':'status-parked'}">${esc(order.service)}</span></td><td><span class="company-status-pill ${statusClass(order.status)}">${esc(statusLabel(order.status))}</span></td><td>${esc(dateFormat.format(order.date))}</td><td><button class="table-action" type="button" data-order-details="${esc(order.id)}">View details</button></td></tr>`;}).join('');
        $('company-history-empty').hidden=rows.length>0;
    }

    function renderCouriers() {
        const query=$('courier-search').value.trim().toLowerCase(),status=$('courier-status-filter').value;
        const rows=couriers.filter(person=>{const item=vehicle(person.vehicleId),haystack=`${person.name} ${person.id} ${person.email} ${item?.plate||''} ${item?.brand||''}`.toLowerCase();return(!query||haystack.includes(query))&&(status==='all'||person.status===status);});
        $('courier-summary').innerHTML=`<span><strong>${couriers.length}</strong> approved couriers</span><span><strong>${couriers.filter(item=>item.status==='on_delivery').length}</strong> on delivery</span><span><strong>${couriers.filter(item=>item.status==='available').length}</strong> available</span>`;
        $('courier-list').innerHTML=rows.map(person=>{const item=vehicle(person.vehicleId),initials=person.name.split(/\s+/).map(part=>part[0]).slice(0,2).join('');return `<article class="courier-card"><div class="courier-card-heading"><span class="courier-photo">${esc(initials)}</span><div><h2>${esc(person.name)}</h2><p>${esc(person.id)} · ${esc(person.email)}</p></div></div><span class="company-status-pill ${statusClass(person.status)}">${esc(statusLabel(person.status))}</span><div class="courier-details"><div><span>Current vehicle</span><strong>${person.vehicleId?`${esc(item.brand)} ${esc(item.model)} · ${esc(item.plate)}`:'No vehicle assigned'}</strong></div><div><span>Current order</span><strong>${esc(person.orderId||'No active order')}</strong></div><div><span>Performance</span><strong>★ ${(person.rating===null?'Not rated':person.rating.toFixed(1))} · ${person.deliveries} deliveries</strong></div></div><button class="table-action" type="button" data-remove-courier="${person.dbId}">Remove Courier</button></article>`;}).join('');
        $('courier-empty').hidden=rows.length>0;
    }

    function showVehicleDetails(id) {
        const item=vehicle(id);if(!item)return;
        const person=courier(item.courierId);
        $('vehicle-dialog-title').textContent=`${item.brand} ${item.model} · ${item.plate}`;
        $('vehicle-dialog-content').innerHTML=`<div class="dialog-detail-grid"><div><span>Vehicle ID</span><strong>${esc(item.id)}</strong></div><div><span>Operational status</span><strong>${esc(statusLabel(item.status))}</strong></div><div><span>Type and fuel</span><strong>${esc(item.type)} · ${esc(item.fuel)}</strong></div><div><span>Year and colour</span><strong>${item.year} · ${esc(item.color)}</strong></div><div><span>Current courier</span><strong>${esc(person?.name||'Not assigned')}</strong></div><div><span>Current order</span><strong>${esc(item.orderId||'No active order')}</strong></div></div><div class="dialog-documents"><h3>Document status</h3>${item.docs.map(doc=>{const state=documentState(doc);return `<div class="dialog-document-row"><span>${esc(doc.name)}</span><span class="company-status-pill status-${state.level}">${esc(state.label)}</span></div>`;}).join('')}</div>`;
        $('vehicle-details-dialog').showModal();
    }
    function showOrderDetails(id) {
        const order=liveOrders.find(item=>item.id===id)||history.find(item=>item.id===id);if(!order)return;
        const person=courier(order.courierId),item=vehicle(order.vehicleId),isLive=liveOrders.includes(order);
        $('order-dialog-title').textContent=order.id;
        $('order-dialog-content').innerHTML=`<div class="dialog-detail-grid"><div><span>Client</span><strong>${esc(order.client)}</strong></div><div><span>Status</span><strong>${esc(statusLabel(order.status))}</strong></div><div><span>Pickup</span><strong>${esc(order.origin)}</strong></div><div><span>Destination</span><strong>${esc(order.destination)}</strong></div><div><span>Courier</span><strong>${esc(person.name)} · ${esc(person.id)}</strong></div><div><span>Vehicle</span><strong>${esc(item.brand)} ${esc(item.model)} · ${esc(item.plate)}</strong></div><div><span>Service</span><strong>${esc(order.service)}</strong></div><div><span>${isLive?'Expected delivery':'Order date'}</span><strong>${esc(isLive?dateTimeFormat.format(order.expectedAt):dateFormat.format(order.date))}</strong></div>${isLive?`<div><span>Distance</span><strong>${order.distance.toLocaleString('en-GB')} km</strong></div><div><span>Cargo</span><strong>${esc(order.cargo)}</strong></div>`:''}${order.cancellation?`<div><span>Cancellation reason</span><strong>${esc(order.cancellation)}</strong></div>`:''}</div>`;
        $('order-details-dialog').showModal();
    }

    let notifications=warnings().map(({vehicle:item,doc,state},index)=>({id:index+1,title:state.level==='expired'?'Document expired':'Document expiring soon',message:`${item.plate}: ${doc.name.toLowerCase()} — ${state.label}.`,vehicleId:item.id}));
    function renderNotifications() {
        const list=$('company-notification-list'),count=$('company-notification-count');
        count.textContent=String(notifications.length);count.hidden=!notifications.length;
        $('company-notification-empty').hidden=notifications.length>0;
        $('clear-company-notifications').disabled=!notifications.length;
        list.innerHTML=notifications.map(note=>`<li class="company-notification-item"><span class="company-notification-icon">!</span><button class="company-notification-body table-action" type="button" data-notification-vehicle="${esc(note.vehicleId)}"><strong>${esc(note.title)}</strong><span>${esc(note.message)}</span></button><button class="company-notification-remove" type="button" data-remove-notification="${note.id}" aria-label="Delete notification">×</button></li>`).join('');
    }

    let companyVehicleFormIndex=0;
    function companyVehicleCard() {
        const index=companyVehicleFormIndex++;
        return `<section class="company-vehicle-form-card" data-company-vehicle-card="${index}"><div class="company-vehicle-card-heading"><h3>Vehicle</h3><button type="button" class="company-vehicle-remove" data-remove-company-vehicle>Remove vehicle</button></div><div class="company-vehicle-type-group"><span>Vehicle Type *</span><div class="company-vehicle-types">${[['motorcycle','Motorcycle'],['car','Car'],['van','Van'],['truck','Truck']].map(([value,label],optionIndex)=>`<label><input type="radio" name="company-vehicle-type-${index}" value="${value}"${optionIndex===0?' required':''}><span>${label}</span></label>`).join('')}</div></div><div class="company-vehicle-fields"><label class="company-vehicle-field"><span>Brand *</span><input name="brand" type="text" maxlength="80" placeholder="e.g. Mercedes-Benz" required></label><label class="company-vehicle-field"><span>Model *</span><input name="model" type="text" maxlength="80" placeholder="e.g. Sprinter" required></label><label class="company-vehicle-field"><span>Color *</span><input name="color" type="text" maxlength="50" placeholder="e.g. White" required></label><label class="company-vehicle-field"><span>Year *</span><input name="year" type="text" inputmode="numeric" maxlength="4" pattern="20(?:[01][0-9]|2[0-6])" title="Enter a year between 2000 and 2026." placeholder="2026" required></label><label class="company-vehicle-field"><span>License Plate *</span><input name="plate" type="text" maxlength="8" placeholder="AA-12-BB" required></label><label class="company-vehicle-field"><span>Fuel Type *</span><select name="fuel" required><option value="">Select fuel type</option><option value="Diesel">Diesel</option><option value="Gasoline">Gasoline</option><option value="Gas">Gas</option><option value="Electric">Electric</option><option value="Hybrid">Hybrid</option></select></label><label class="company-vehicle-field"><span>Maximum Weight (kg) *</span><input name="maxWeight" type="text" inputmode="numeric" placeholder="3500" required></label><label class="company-vehicle-field"><span>Maximum Volume (m³) *</span><input name="maxVolume" type="text" inputmode="decimal" placeholder="12" required></label></div><div class="company-vehicle-documents">${[['registration','Vehicle Registration Certificate'],['inspection','Vehicle Inspection Certificate'],['insurance','Vehicle Insurance Certificate']].map(([name,label])=>`<label class="company-vehicle-upload"><span>${label}</span><input name="${name}" type="file" accept=".pdf,.jpg,.jpeg,.png"><span class="company-vehicle-upload-button">Choose file</span><span class="company-vehicle-file-name">No file selected.</span></label>`).join('')}</div></section>`;
    }
    function refreshCompanyVehicleCards() {
        const cards=[...$('company-vehicle-form-list').querySelectorAll('[data-company-vehicle-card]')];
        cards.forEach((card,index)=>{card.querySelector('h3').textContent=`Vehicle ${index+1}`;card.querySelector('[data-remove-company-vehicle]').disabled=cards.length===1;});
        $('company-vehicle-form-count').textContent=`${cards.length} vehicle${cards.length===1?'':'s'} in this request`;
    }
    function addCompanyVehicleCard() {
        $('company-vehicle-form-list').insertAdjacentHTML('beforeend',companyVehicleCard());
        refreshCompanyVehicleCards();
    }
    function companyVehicleErrorElement(field) {
        const card=field.closest('[data-company-vehicle-card]');
        const key=field.type==='radio'?'vehicle-type':field.name;
        const id=`company-vehicle-error-${card.dataset.companyVehicleCard}-${key}`;
        let error=card.querySelector(`#${id}`);
        if(!error){
            error=document.createElement('p');error.id=id;error.className='company-field-error';error.setAttribute('aria-live','polite');
            const container=field.type==='radio'?field.closest('.company-vehicle-type-group'):field.type==='file'?field.closest('.company-vehicle-upload'):field.closest('.company-vehicle-field');
            container.append(error);
        }
        field.setAttribute('aria-describedby',id);
        return error;
    }
    function showCompanyVehicleError(field,message) {
        field.setCustomValidity(message);
        field.setAttribute('aria-invalid',String(Boolean(message)));
        companyVehicleErrorElement(field).textContent=message;
        if(field.type==='radio')field.closest('.company-vehicle-types').classList.toggle('is-invalid',Boolean(message));
        if(field.type==='file')field.closest('.company-vehicle-upload').classList.toggle('is-invalid',Boolean(message));
    }
    function validateCompanyVehicleForm() {
        const cards=[...$('company-vehicle-form-list').querySelectorAll('[data-company-vehicle-card]')];
        const batchPlates=[];
        let firstInvalid=null;
        cards.forEach(card=>{
            const fields=[...card.querySelectorAll('input,select')];
            fields.forEach(field=>showCompanyVehicleError(field,''));
            const type=card.querySelector('input[type="radio"]:checked');
            const firstType=card.querySelector('input[type="radio"]');
            if(!type){showCompanyVehicleError(firstType,'Select a vehicle type.');firstInvalid??=firstType;}
            fields.filter(field=>field.required&&field.type!=='radio').forEach(field=>{if(!field.value.trim()){showCompanyVehicleError(field,'Complete this field for the vehicle.');firstInvalid??=field;}});
            const year=card.querySelector('[name="year"]');
            if(year.value&&(!/^\d{4}$/.test(year.value)||Number(year.value)<2000||Number(year.value)>2026)){showCompanyVehicleError(year,'Enter a four-digit year between 2000 and 2026.');firstInvalid??=year;}
            const plate=card.querySelector('[name="plate"]');
            if(plate.value&&!/^(?:[A-Z]{2}|\d{2})-(?:[A-Z]{2}|\d{2})-(?:[A-Z]{2}|\d{2})$/.test(plate.value)){showCompanyVehicleError(plate,'Use the licence plate format XX-XX-XX.');firstInvalid??=plate;}
            if(plate.value&&(vehicles.some(item=>item.plate===plate.value)||batchPlates.includes(plate.value))){showCompanyVehicleError(plate,'This licence plate is already registered or included in this request.');firstInvalid??=plate;}
            if(plate.value)batchPlates.push(plate.value);
            ['maxWeight','maxVolume'].forEach(name=>{const field=card.querySelector(`[name="${name}"]`);if(field.value&&(!/^\d+(?:[.,]\d+)?$/.test(field.value)||Number(field.value.replace(',','.'))<=0)){showCompanyVehicleError(field,'Enter a value greater than zero.');firstInvalid??=field;}});
            fields.filter(field=>field.type==='file'&&field.files.length).forEach(field=>{if(!/\.(pdf|jpe?g|png)$/i.test(field.files[0].name)){showCompanyVehicleError(field,'Use a PDF, JPG or PNG file.');firstInvalid??=field;}});
        });
        if(firstInvalid){firstInvalid.focus({preventScroll:true});firstInvalid.closest('[data-company-vehicle-card]').scrollIntoView({behavior:'smooth',block:'center'});return false;}
        return true;
    }
    async function submitCompanyVehicles(event) {
        event.preventDefault();
        const form=$('company-vehicle-registration-form'),error=$('company-vehicle-form-error'),submit=form.querySelector('[type="submit"]');
        if(submit.disabled)return;
        error.textContent='';
        if(!validateCompanyVehicleForm()){error.textContent='Review the highlighted vehicle information before submitting.';return;}
        const body=new FormData();
        const fields={brand:'brand',model:'model',color:'vehicle_color',year:'vehicle_year',plate:'license_plate',maxWeight:'max_weight',maxVolume:'max_volume'};
        const fuels={Diesel:'diesel',Gasoline:'petrol',Gas:'gas',Electric:'electric',Hybrid:'hybrid'};
        Array.from($('company-vehicle-form-list').querySelectorAll('[data-company-vehicle-card]')).forEach((card,index)=>{
            body.append('vehicles['+index+'][vehicle_type]',card.querySelector('input[type="radio"]:checked').value);
            for(const [name,key] of Object.entries(fields))body.append('vehicles['+index+']['+key+']',card.querySelector('[name="'+name+'"]').value.trim());
            body.append('vehicles['+index+'][fuel_type]',fuels[card.querySelector('[name="fuel"]').value]);
            for(const name of ['registration','inspection','insurance']){const file=card.querySelector('[name="'+name+'"]').files[0];if(file)body.append('vehicles['+index+'][vehicle_'+name+'_document]',file);}
        });
        submit.disabled=true;
        try{
            const response=await fetch('backend/api/auth.php?action=register_company_vehicle',{method:'POST',body}),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not submit your vehicles for approval.');
            $('company-vehicle-registration-dialog').close();$('company-vehicle-registration-success').showModal();
            form.reset();$('company-vehicle-form-list').innerHTML='';companyVehicleFormIndex=0;addCompanyVehicleCard();
            fleetSignature=null;await refreshCompanyFleet(true);
        }catch(failure){error.textContent=failure.message;}finally{submit.disabled=false;}
    }

    function showView(name) {
        const valid=['overview','fleet','operations','history','couriers'];
        if(!valid.includes(name))name='overview';
        document.querySelectorAll('[data-company-view]').forEach(view=>view.hidden=view.dataset.companyView!==name);
        document.querySelectorAll('.company-navbar .nav-links a').forEach(link=>link.setAttribute('aria-current',link.hash===`#${name}`?'page':'false'));
        document.querySelectorAll('.company-dropdown').forEach(menu=>menu.open=false);
        const heading=document.querySelector(`[data-company-view="${name}"] h1`);if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}
        if(name==='fleet')renderFleet();
        if(name==='operations')renderOperations();
        if(name==='history')renderHistory();
        if(name==='couriers')renderCouriers();
        window.scrollTo({top:0,behavior:'smooth'});
    }

    refreshCompanyFleet();setInterval(()=>{if(!document.hidden&&!removalPending)refreshCompanyFleet();},5000);window.addEventListener('focus',refreshCompanyFleet);
    populateHistoryFilters();renderOperationalSummary();renderWarnings();renderOverviewOperations();renderFleet();renderOperations();renderHistory();renderCouriers();renderNotifications();addCompanyVehicleCard();
    ['fleet-search','fleet-status-filter','fleet-document-filter'].forEach(id=>$(id).addEventListener('input',renderFleet));
    $('operations-filter').addEventListener('change',renderOperations);
    ['history-search','history-vehicle-filter','history-courier-filter','history-status-filter'].forEach(id=>$(id).addEventListener('input',renderHistory));
    ['courier-search','courier-status-filter'].forEach(id=>$(id).addEventListener('input',renderCouriers));
    $('open-company-vehicle-registration').addEventListener('click',()=>{$('company-vehicle-form-error').textContent='';$('company-vehicle-registration-dialog').showModal();});
    $('add-company-vehicle').addEventListener('click',addCompanyVehicleCard);
    $('company-vehicle-registration-form').addEventListener('submit',submitCompanyVehicles);
    $('company-vehicle-form-list').addEventListener('click',event=>{const button=event.target.closest('[data-remove-company-vehicle]');if(!button||button.disabled)return;button.closest('[data-company-vehicle-card]').remove();refreshCompanyVehicleCards();});
    $('company-vehicle-form-list').addEventListener('input',event=>{const field=event.target;if(!(field instanceof HTMLInputElement))return;if(field.type==='radio'){field.closest('[data-company-vehicle-card]').querySelectorAll('input[type="radio"]').forEach(option=>showCompanyVehicleError(option,''));return;}showCompanyVehicleError(field,'');if(field.name==='plate'){const characters=field.value.replace(/[^a-z0-9]/gi,'').toUpperCase().slice(0,6);field.value=characters.match(/.{1,2}/g)?.join('-')||'';}if(['year','maxWeight'].includes(field.name))field.value=field.value.replace(/\D/g,'');});
    $('company-vehicle-form-list').addEventListener('change',event=>{const field=event.target;if(!(field instanceof HTMLInputElement||field instanceof HTMLSelectElement))return;showCompanyVehicleError(field,'');if(field instanceof HTMLInputElement&&field.type==='file')field.closest('.company-vehicle-upload').querySelector('.company-vehicle-file-name').textContent=field.files.length?field.files[0].name:'No file selected.';});
    document.addEventListener('click',event=>{
        const resubmit=event.target.closest('[data-resubmit-vehicle]');if(resubmit){openVehicleResubmission(Number(resubmit.dataset.resubmitVehicle),'company',async()=>{fleetSignature=null;await refreshCompanyFleet(true);showView('fleet');}).catch(error=>alert(error.message));return;}
        const removal=event.target.closest('[data-remove-vehicle],[data-remove-courier]');if(removal){removeCompanyMember(removal.hasAttribute('data-remove-vehicle')?'vehicle':'courier',removal.dataset.removeVehicle||removal.dataset.removeCourier,removal);return;}
        const vehicleButton=event.target.closest('[data-vehicle-details]');if(vehicleButton)showVehicleDetails(vehicleButton.dataset.vehicleDetails);
        const orderButton=event.target.closest('[data-order-details]');if(orderButton)showOrderDetails(orderButton.dataset.orderDetails);
        const removeButton=event.target.closest('[data-remove-notification]');if(removeButton){notifications=notifications.filter(note=>String(note.id)!==removeButton.dataset.removeNotification);renderNotifications();}
        const noteButton=event.target.closest('[data-notification-vehicle]');if(noteButton){location.hash='fleet';setTimeout(()=>showVehicleDetails(noteButton.dataset.notificationVehicle),0);}
    });
    document.querySelectorAll('[data-close-company-dialog]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog').close()));
    $('clear-company-notifications').addEventListener('click',()=>{notifications=[];renderNotifications();});
    window.addEventListener('hashchange',()=>showView(location.hash.slice(1)));
    showView(location.hash.slice(1)||'overview');
})();
