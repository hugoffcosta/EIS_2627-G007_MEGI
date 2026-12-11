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
    if (!data.ok || data.user.role !== 'client') {
      window.location.replace('Login Client_HTML.html');
      return;
    }
    document.documentElement.style.visibility = '';
  })
  .catch(() => window.location.replace('Login Client_HTML.html'));
(() => {
  'use strict';
  const ORDER_KEY='cms.client.orders.v1';
  let serverRatings={};
  const SESSION_KEY='cms.client.session.v1';
  const $=id=>document.getElementById(id);
  const readJSON=(key,fallback)=>{try{const data=JSON.parse(localStorage.getItem(key));return data??fallback;}catch{return fallback;}};
  const safeWrite=(key,value)=>{try{localStorage.setItem(key,JSON.stringify(value));return true;}catch{return false;}};
  let profile={name:'',email:'',phone:'',type:'',address:'',postal:'',city:'',company:''};
  const allOrders=()=>{const rows=readJSON(ORDER_KEY,[]);return Array.isArray(rows)?rows.filter(o=>o&&typeof o.id==='string'):[];};
  // Sprint 2: as encomendas vêm da base de dados (backend/api/orders.php?action=mine)
  let serverOrders=[],ordersLoading=false,detailOrderId=null;
  const PHASE_LABELS={initiated:"Accepted",picked_up:"Picked up",in_transit:"In transit",delivery_day:"Out for delivery",completed:"Completed",cancelled:"Cancelled",rto:"On hold (RTO)"};
  const orderList=()=>serverOrders;
  const STATUS_LABELS={pending:'Initiated',paid:'Paid',assigned:'Accepted',in_transit:'In transit',delivered:'Completed',failed:'Delivery attempt unsuccessful',cancelled:'Cancelled',rto:'On hold (RTO)',returned:'Returned'};
  function addressSummary(address,fallback){
    const parts=String(address||'').split(',').map(part=>part.trim()).filter(part=>part&&!/^(?:PRT|PT|Portugal|Portuguese Republic)$/i.test(part)&&!/^\d{4}(?:-\d{3})?$/.test(part));
    if(!parts.length)return fallback;
    return [...new Set(parts.length>3?[parts[0],...parts.slice(-2)]:parts)].join(', ');
  }
  function fromServer(o){const created=String(o.created_at||'').replace(' ','T'),pickup=o.pickup_address||'',dropoff=o.dropoff_address||'',status=o.order_status==='rto'?STATUS_LABELS.rto:(PHASE_LABELS[o.courier_phase]||STATUS_LABELS[o.order_status]||o.order_status);const products=(o.products||[]).map(p=>({quantity:Number(p.quantity),description:p.description,category:p.category}));return {id:`ORD-${o.order_id}`,orderId:Number(o.order_id),orderStatus:o.order_status,status,pickupPointDetails:o.pickup_point_name?{name:o.pickup_point_name,reason:o.pickup_point_reason||''}:null,pickup,dropoff,origin:addressSummary(pickup,'Origin'),destination:addressSummary(dropoff,'Destination'),originLat:Number(o.origin_lat),originLng:Number(o.origin_long),destLat:Number(o.dest_lat),destLng:Number(o.dest_long),requestedDeliveryAt:o.requested_delivery_at?String(o.requested_delivery_at).replace(' ','T'):'',paidAt:o.paid_at?String(o.paid_at).replace(' ','T'):'',pickupAt:o.pickup_at?String(o.pickup_at).replace(' ','T'):'',expectedDeliveryAt:o.expected_delivery_time?String(o.expected_delivery_time).replace(' ','T'):'',date:String(o.expected_delivery_time||'').slice(0,10),service:o.service_type==='express'?'Express':'Standard',price:Number(o.price),distanceKm:Number(o.distance_km),products,cargo:products.map(p=>`${p.quantity}× ${p.description}`).join(', '),weight:Number(o.total_weight_kg),volume:Number(o.total_volume_m3),notes:o.notes||'',courier:o.courier_name||'',courierId:o.courier_id||null,vehicleId:o.vehicle_id||null,paymentMethod:o.payment_method||'',vehicle:o.vehicle_name?[o.vehicle_name,o.license_plate].filter(Boolean).join(' · '):'Not assigned',deliveryCode:o.delivery_code||'',codeValidatedAt:o.code_validated_at?String(o.code_validated_at).replace(' ','T'):'',rtoFee:o.rto_fee!==null?Number(o.rto_fee):null,rtoReason:o.rto_reason||'',actualWeight:o.actual_weight_kg!==null?Number(o.actual_weight_kg):null,demoMessage:o.order_status==='rto'?`On hold: the courier weighed your parcel at ${Number(o.actual_weight_kg).toFixed(2)} kg (you declared ${Number(o.total_weight_kg).toFixed(2)} kg). An extra payment of ${Number(o.rto_fee).toFixed(2)} € is needed to continue the delivery.`:(o.order_status==='pending'?'Awaiting payment: it will be sent to couriers after payment.':''),createdAt:created,timeline:[{status:'Initiated',date:created},...(o.paid_at?[{status:'Paid',date:String(o.paid_at).replace(' ','T')}]:[]),...(o.events||[]).map(event=>({status:PHASE_LABELS[event.phase]||event.phase,date:String(event.created_at).replace(' ','T')}))]};}
  async function loadOrders(){
    if(ordersLoading)return;ordersLoading=true;
    try{
      const response=await fetch('backend/api/orders.php?action=mine',{cache:'no-store'}),data=await response.json();
      if(response.ok&&data.ok){
        serverRatings=Object.fromEntries(data.orders.filter(o=>o.review_score!==null&&o.review_score!==undefined).map(o=>['ORD-'+o.order_id,{score:Number(o.review_score),comment:o.review_comment||'',createdAt:o.review_created_at}]));
        serverOrders=data.orders.map(fromServer);renderAll();
        const dialog=$('client-order-dialog');
        if(dialog.open&&detailOrderId){const order=serverOrders.find(order=>order.orderId===detailOrderId);if(order)openDetails(order);}
      }
    }catch{}finally{ordersLoading=false;}
  }
  setInterval(()=>{if(!document.hidden)loadOrders();},5000);
  window.addEventListener('focus',loadOrders);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)loadOrders();});
    // Sprint 2 (WP1): pagamento com o MockGateway. O servidor cria o pagamento e devolve o URL da página de pagamento.
  async function startPayment(orderId,method,details){try{const response=await fetch('backend/api/orders.php?action=pay',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:orderId,payment_method:method,payment_details:details})}),data=await response.json();if(!response.ok||!data.ok){alert(data.error||'Could not start the payment.');return false;}window.location.href=data.payment_url;return true;}catch{alert('Could not reach the server. Check that Apache and MySQL are running in XAMPP.');return false;}}
  // Ao voltar do MockGateway (…/Menu_clientHTML.html?payment_intent=pi_…), o servidor confirma o resultado junto do MockGateway.
    // WP4: pagamento da diferença (RTO). O regresso é tratado pelo mesmo handlePaymentReturn (confirm_payment).
  // WP4: explica ao cliente porque tem de pagar mais (peso real superior ao declarado) e só depois o envia para o MockGateway.
  function rtoBreakdown(order){const m=/New price ([\d.]+) EUR \(was ([\d.]+) EUR\): difference ([\d.]+) EUR \+ origin-destination distance ([\d.]+) km x ([\d.]+) EUR = ([\d.]+) EUR/.exec(order.rtoReason||'');return m?{newPrice:+m[1],oldPrice:+m[2],difference:+m[3],km:+m[4],rateKm:+m[5],total:+m[6]}:null;}
  function startRtoPayment(order){
    const b=rtoBreakdown(order),dialog=document.createElement('dialog');dialog.className='courier-dialog compact-dialog';
    const form=document.createElement('form');
    form.append(node('h2','',`Extra payment needed for ${order.id}`));
    form.append(node('p','',`When collecting your parcel, the courier weighed it at ${fmt(order.actualWeight,2)} kg, but ${fmt(order.weight,2)} kg was declared. Because the real weight is higher, the delivery is on hold (Return to Origin) until the extra amount is paid.`));
    if(b){
      const dl=node('dl','client-dialog-grid');
      for(const [k,v] of [['Declared weight',`${fmt(order.weight,2)} kg`],['Real weight',`${fmt(order.actualWeight,2)} kg`],['Price you paid',euro(b.oldPrice)],['Price with the real weight',euro(b.newPrice)],['Price difference',euro(b.difference)],['Return-to-origin charge',`${fmt(b.km,2)} km × ${euro(b.rateKm)}/km = ${euro(Math.round((b.total-b.difference)*100)/100)}`],['Total to pay',euro(order.rtoFee)]]){const r=node('div');r.append(node('dt','',k),node('dd','',v));dl.append(r);}
      form.append(dl);
      if(b.difference===0)form.append(node('p','client-note','The price difference is 0 € because your parcel is charged by its volume, which already counted more than the real weight. The amount to pay is the return-to-origin distance charge.'));
    } else form.append(node('p','client-note',order.rtoReason));
    form.append(node('p','client-note','After the payment is approved, your parcel is released and the courier continues the delivery. You will now be redirected to MockGateway to pay.'));
    const feedback=node('p','client-feedback');feedback.setAttribute('role','alert');
    const actions=node('div','client-form-actions'),cancel=node('button','back-button','Not now'),pay=node('button','submit-button',`Pay ${euro(order.rtoFee)} with MockGateway →`);
    cancel.type='button';pay.type='button';actions.append(cancel,pay);form.append(feedback,actions);
    dialog.append(form);document.body.append(dialog);
    cancel.addEventListener('click',()=>dialog.close());dialog.addEventListener('close',()=>dialog.remove());
    pay.addEventListener('click',async()=>{
      pay.disabled=true;cancel.disabled=true;feedback.textContent='Opening MockGateway…';
      try{const response=await fetch('backend/api/reweigh.php?action=pay_rto',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:order.orderId})}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not start the payment.');window.location.href=data.payment_url;}
      catch(error){feedback.textContent=error instanceof TypeError?'Could not reach the server. Check that Apache and MySQL are running in XAMPP.':error.message;pay.disabled=false;cancel.disabled=false;}
    });
    dialog.showModal();
  }
  async function handlePaymentReturn(){const intent=new URLSearchParams(location.search).get('payment_intent');if(!intent)return;history.replaceState(null,'',location.pathname+'#orders');showView();try{const response=await fetch('backend/api/orders.php?action=confirm_payment',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({payment_intent:intent})}),data=await response.json();if(!response.ok||!data.ok)notify('Payment not confirmed',data.error||'Could not confirm the payment.');else if(data.result==='approved')notify('Payment approved',data.type==='rto'?`ORD-${data.order_id}: the RTO fee was paid. The delivery can continue.`:`ORD-${data.order_id} is paid and was sent to couriers.`);else if(data.result==='declined')notify('Payment cancelled',`ORD-${data.order_id} was not paid. You can try again with "Pay now".`);else notify('Payment pending',`ORD-${data.order_id}: the payment has no final result yet. You can try again with "Pay now".`);}catch{notify('Payment not confirmed','Could not reach the server to confirm the payment.');}loadOrders();}
  const toNumber=val=>Number(val);
  const fmt=(x,d=2)=>new Intl.NumberFormat('pt-PT',{maximumFractionDigits:d}).format(Number(x));
  const euro=x=>new Intl.NumberFormat('pt-PT',{style:'currency',currency:'EUR'}).format(Number(x));
  const now=()=>new Date().toISOString();
  const demoAttemptStart=Date.now()-60*60*1000;
  const demoAttemptTimestamp=minutes=>new Date(demoAttemptStart+minutes*60*1000).toISOString();
  const localDay=()=>{const d=new Date();return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;};
  const formattedDate=x=>{if(!x)return '—';const d=new Date(x);return Number.isNaN(d.getTime())?String(x):d.toLocaleString('en-GB',{dateStyle:'medium',timeStyle:x.includes('T')?'short':undefined});};
  const initials=name=>(name.trim().split(/\s+/).slice(0,2).map(s=>s[0]?.toUpperCase()||'').join('')||'CL');
  function node(tag,cls='',text){const el=document.createElement(tag);if(cls)el.className=cls;if(text!==undefined)el.textContent=text;return el;}
  function updateUser(){const first=profile.name.split(/\s+/)[0]||'Client';$('client-first-name').textContent=first+'.';$('client-header-name').textContent=profile.name;$('client-hero-fullname').textContent=profile.name;$('client-initials').textContent=initials(profile.name);$('client-hero-avatar').textContent=initials(profile.name);}
  updateUser();
  const notifications=[];
  function notify(title,message){notifications.unshift({title,message,time:now()});renderNotifications();}
  function notificationIcon(path){const svg=document.createElementNS('http://www.w3.org/2000/svg','svg'),shape=document.createElementNS('http://www.w3.org/2000/svg','path');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');shape.setAttribute('d',path);svg.append(shape);return svg;}
  function renderNotifications(){
    const list=$('client-notification-list');list.replaceChildren();
    for(const item of notifications){
      const li=node('li','notification-item'+(item.read?'':' is-unread')),open=node('button','notification-open'),icon=node('span','notification-icon'),body=node('span','notification-body'),remove=node('button','notification-remove');
      open.type='button';remove.type='button';
      icon.append(notificationIcon('m12 3 9 5-9 5-9-5 9-5Zm-9 5v10l9 5 9-5V8M12 13v10'));
      const time=node('time','notification-time',new Intl.DateTimeFormat('en-GB',{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}).format(new Date(item.time)));time.dateTime=item.time;
      body.append(node('strong','notification-title',item.title),node('span','notification-message',item.message),time);open.append(icon,body);
      open.addEventListener('click',()=>{if(item.id){updateStoredNotifications('read',[item.id]);}else{item.read=true;renderNotifications();}});
      remove.setAttribute('aria-label','Delete notification: '+item.title);remove.append(notificationIcon('M6 6L18 18M18 6 6 18'));
      remove.addEventListener('click',()=>{if(item.id){updateStoredNotifications('dismiss',[item.id]);}else{notifications.splice(notifications.indexOf(item),1);renderNotifications();}});li.append(open,remove);list.append(li);
    }
    const unread=notifications.filter(item=>!item.read).length,badge=$('client-notification-count');badge.hidden=unread===0;badge.textContent=String(unread);$('client-notifications-total').textContent=String(notifications.length);$('client-notifications-empty').hidden=notifications.length>0;$('client-clear-notifications').disabled=notifications.length===0;
  }
  $('client-notifications').addEventListener('toggle',()=>{if($('client-notifications').open){const ids=notifications.filter(item=>item.id&&!item.read).map(item=>item.id);notifications.filter(item=>!item.id).forEach(item=>item.read=true);if(ids.length)updateStoredNotifications('read',ids);renderNotifications();}});
  document.addEventListener('click',event=>{if(!$('client-notifications').contains(event.target))$('client-notifications').open=false;});
  document.addEventListener('keydown',event=>{if(event.key==='Escape')$('client-notifications').open=false;});
  $('client-clear-notifications').addEventListener('click',()=>{const ids=notifications.filter(item=>item.id).map(item=>item.id);for(let i=notifications.length-1;i>=0;i--)if(!notifications[i].id)notifications.splice(i,1);if(ids.length)updateStoredNotifications('dismiss',ids);renderNotifications();});
  let notificationsBusy=false,notificationsLoaded=false;
  function applyStoredNotifications(rows){
    const known=new Set(notifications.filter(item=>item.id).map(item=>item.id));
    const fresh=rows.some(row=>!known.has(Number(row.notification_id))&&!row.read_at&&['delivery_delay','delivery_reallocation','rto','delivery_code'].includes(row.type));
    for(let i=notifications.length-1;i>=0;i--)if(notifications[i].id)notifications.splice(i,1);
    for(const row of rows)notifications.push({id:Number(row.notification_id),title:({delivery_delay:'Delivery delayed',delivery_reallocation:'New courier assignment',payment:'Payment',rto:'Order on hold (RTO)',delivery_code:'Delivery code'})[row.type]||'TrustPort notification',message:row.message,time:row.created_at.replace(' ','T'),read:!!row.read_at});
    notifications.sort((a,b)=>new Date(b.time)-new Date(a.time));renderNotifications();
    if(notificationsLoaded&&fresh)$('client-notifications').open=true;
    notificationsLoaded=true;
  }
  async function loadStoredNotifications(){
    if(notificationsBusy||document.hidden)return;notificationsBusy=true;
    try{const response=await fetch('backend/api/orders.php?action=client_notifications',{cache:'no-store'});
      // The client session ended (logout, expiry or another login in this browser): go back to the login page.
      if(response.status===401||response.status===403){window.location.replace('Login Client_HTML.html');return;}
      const data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load notifications.');applyStoredNotifications(data.notifications);}
    catch(error){console.error(error);}finally{notificationsBusy=false;}
  }
  async function updateStoredNotifications(operation,ids){
    if(notificationsBusy)return;notificationsBusy=true;
    try{const response=await fetch('backend/api/orders.php?action=client_notifications',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({operation,ids})}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not update notifications.');applyStoredNotifications(data.notifications);}
    catch(error){console.error(error);}finally{notificationsBusy=false;}
  }
  loadStoredNotifications();setInterval(loadStoredNotifications,3000);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)loadStoredNotifications();});
  $('client-logout').addEventListener('click',async()=>{try{await fetch('backend/api/auth.php?action=logout',{method:'POST'});}catch{}try{sessionStorage.removeItem(SESSION_KEY);}catch{}window.location.href='menu_login.html';});
  renderNotifications();
  const statesDone=new Set(['Completed','Cancelled','Returned']);
  function displayOrderStatus(order){return order.status==='Completed'&&order.pickupPointDetails?'Completed at pickup point':order.status;}
  function clsForStatus(status){if(status==='Completed')return 'client-status-completed';if(status==='Cancelled')return 'client-status-cancelled';if(status==='Initiated')return 'client-status-initiated';return 'client-status-progress';}
  function timelineStatus(event){return ({'Picked up':'Left origin (picked up)','Delivery day':'Out for delivery','Delivery attempt unsuccessful':'Delivery attempt unsuccessful','Completed':'Delivered'})[event.status]||event.status;}
  function courierRating(orderId){return serverRatings[orderId]||null;}
  let ratingOrder=null;
  function openCourierRating(order){ratingOrder=order;const saved=courierRating(order.id);$('client-rating-courier').textContent=order.courier||'Assigned courier';$('client-rating-score').value=saved?.score||'';$('client-rating-comment').value=saved?.comment||'';$('client-rating-feedback').textContent='';$('client-rating-dialog').showModal();}
  function openDetails(order){detailOrderId=order.orderId;const dialog=$('client-order-dialog'),area=$('client-dialog-content');area.replaceChildren();area.append(node('h2','',order.id));area.append(node('span',`status-badge ${clsForStatus(order.status)}`,displayOrderStatus(order)));const dl=node('dl','client-dialog-grid'),gps=(lat,lng)=>Number.isFinite(lat)&&Number.isFinite(lng)?`${lat}, ${lng}`:'—';const fields=[['Pickup',order.pickup],['Destination',order.dropoff],['Scheduled pickup',order.pickupAt?new Intl.DateTimeFormat('en-GB',{dateStyle:'medium',timeStyle:'short'}).format(new Date(order.pickupAt)):'Not recorded'],[order.service==='Express'?'Deliver by':'Deliver no earlier than',order.expectedDeliveryAt?new Intl.DateTimeFormat('en-GB',{dateStyle:'medium',timeStyle:'short'}).format(new Date(order.expectedDeliveryAt)):'Calculated after payment'],['Payment confirmed',formattedDate(order.paidAt)],['Service',order.service],['Estimated Price',Number.isFinite(order.price)?euro(order.price):'—'],['Payment Method',order.paymentMethod==='mbway'?'MB WAY':order.paymentMethod==='card'?'Card':order.paymentMethod==='paypal'?'PayPal':order.paymentMethod==='multibanco'?'Multibanco':'—'],['Products',order.products?.map(p=>`${p.quantity} × ${p.description}${p.category?` (${p.category})`:''}`).join('; ')||order.cargo],['Total Weight',`${fmt(order.weight,3)} kg`],['Total Volume',`${fmt(order.volume,4)} m³`],['Delivery code',order.deliveryCode?(order.codeValidatedAt?`${order.deliveryCode} (validated ${formattedDate(order.codeValidatedAt)})`:order.deliveryCode):'Created when a courier accepts the order'],['Real weight (courier)',order.actualWeight!=null?`${fmt(order.actualWeight,2)} kg`:'Not measured yet'],['RTO fee',order.rtoFee>0?euro(order.rtoFee):'—'],['Assigned Vehicle',order.vehicle||'Not assigned'],['Assigned Courier',order.courier||'Not assigned'],['Origin GPS',gps(order.originLat,order.originLng)],['Destination GPS',gps(order.destLat,order.destLng)],['Created',formattedDate(order.createdAt)]];
    if(order.status==='Completed'&&order.pickupPointDetails)fields.push(['Pickup point name',order.pickupPointDetails.name],['Reason for pickup point delivery',order.pickupPointDetails.reason]);
    for(const [k,v] of fields){const r=node('div'),dt=node('dt','',k),dd=node('dd','',String(v??'—'));r.append(dt,dd);dl.append(r);}area.append(dl);
    const h=node('h3','','Order Timeline');h.style.fontSize='19px';area.append(h);
    const history=node('ol','client-timeline');history.style.padding='10px 0 10px 24px';history.style.fontSize='13px';
    (order.timeline||[]).forEach(event=>{const details=[event.reason,event.pickupPoint?`Left at ${event.pickupPoint}`:''].filter(Boolean).join(' — ');history.append(node('li','',`${timelineStatus(event)}${details?` — ${details}`:''} · ${formattedDate(event.date)}`));});area.append(history);
    if(order.status==='Completed')area.append(node('p','client-note',`Delivery marked completed by ${order.courier||'the courier'}. Electronic proof of delivery is handled in the Courier area.`));
    if(!dialog.open)dialog.showModal();
  }
  $('client-order-dialog').addEventListener('close',()=>{detailOrderId=null;});
  $('client-dialog-close').addEventListener('click',()=>$('client-order-dialog').close());
  $('client-rating-close').addEventListener('click',()=>$('client-rating-dialog').close());
  let ratingSaving=false;
  $('client-rating-form').addEventListener('submit',async event=>{
    event.preventDefault();if(!ratingOrder||ratingSaving)return;
    const order=ratingOrder,score=Number($('client-rating-score').value),comment=$('client-rating-comment').value.trim(),button=event.currentTarget.querySelector('[type="submit"]');
    if(!Number.isInteger(score)||score<1||score>5){$('client-rating-feedback').textContent='Choose a rating from 1 to 5.';return;}
    ratingSaving=true;button.disabled=true;$('client-rating-feedback').textContent='Saving rating...';
    try{
      const response=await fetch('backend/api/ratings.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:order.orderId,rating:score,comment})}),data=await response.json();
      if(!response.ok||!data.ok)throw Error(data.error||'Could not save your rating.');
      serverRatings[order.id]=data.rating;
      if(ratingOrder?.id===order.id){$('client-rating-dialog').close();ratingOrder=null;}
      notify('Courier rated',`Your rating for ${order.courier||'the courier'} was saved.`);renderAll();await loadOrders();
    }catch(error){$('client-rating-feedback').textContent=error.message;}finally{ratingSaving=false;button.disabled=false;}
  });
  function orderCard(order,showInvoice=false){const card=node('article','client-order-card'),top=node('div','client-order-top');top.append(node('span','client-order-id',order.id),node('span',`status-badge ${clsForStatus(order.status)}`,displayOrderStatus(order)));card.append(top,node('h3','',`${order.origin} → ${order.destination}`));if(order.demoMessage)card.append(node('p','client-demo-context',order.demoMessage));else if(order.demoExample)card.append(node('p','client-demo-context',`No one was home at the delivery attempt; the parcel was left at ${order.pickupPoint}.`));const dl=node('dl','client-order-meta');for(const [label,value] of [[order.service==='Express'?'Deliver by':'Deliver no earlier than',order.expectedDeliveryAt?formattedDate(order.expectedDeliveryAt):'Calculated after payment'],['Products',`${order.products?.length||1} item(s)`],['Total weight',`${fmt(order.weight,3)} kg`],['Created',formattedDate(order.createdAt)]]){const r=node('div');r.append(node('dt','',label),node('dd','',value));dl.append(r);}card.append(dl);if(order.status==='Completed'&&order.courier)card.append(node('p','client-courier-assignment',`Courier: ${order.courier}`));const acts=node('div','client-order-actions');const view=node('button','client-text-link','View details →');view.type='button';view.addEventListener('click',()=>{openDetails(order);loadOrders();});acts.append(view);
    if(order.status==='Completed'){const saved=courierRating(order.id);if(saved)acts.append(node('span','client-rating-saved',`Rated ${saved.score}/5 ★`));const rate=node('button','client-text-link',saved?'Update rating':'Rate courier');rate.type='button';rate.addEventListener('click',()=>openCourierRating(order));acts.append(rate);if(showInvoice&&order.orderStatus==='delivered'){const invoice=node('a','client-text-link','Download Invoice');invoice.href='backend/api/download_invoice.php?order_id='+encodeURIComponent(order.orderId);invoice.target='_blank';invoice.rel='noopener noreferrer';acts.append(invoice);}}
        if(order.status==='Initiated'){const pay=node('button','client-text-link','Pay now →');pay.type='button';pay.addEventListener('click',()=>openPaymentForm(order));acts.append(pay);}
    // WP5: código de entrega (dar ao estafeta só quando receber a encomenda) e ficheiro .txt
    if(order.deliveryCode&&!statesDone.has(order.status)){const code=node('p','client-delivery-code');code.append('Delivery code: ',node('strong','',order.deliveryCode));card.append(code);const file=node('a','client-text-link','Download code (.txt) →');file.href=`backend/api/delivery_code.php?order_id=${order.orderId}`;file.setAttribute('download','');acts.append(file);}
    if(order.status==='On hold (RTO)'&&order.rtoFee>0){const payRto=node('button','client-text-link',`See why and pay extra ${euro(order.rtoFee)} →`);payRto.type='button';payRto.addEventListener('click',()=>startRtoPayment(order));acts.append(payRto);}
    if(order.status==='Initiated'){const cancel=node('button','client-cancel-button','Cancel Order');cancel.type='button';cancel.setAttribute('aria-label',`Cancel ${order.id}`);cancel.addEventListener('click',async()=>{if(!confirm(`Cancel order ${order.id}?`))return;try{const response=await fetch('backend/api/orders.php?action=cancel',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:order.orderId})}),data=await response.json();if(!response.ok||!data.ok){alert(data.error||'Could not cancel this order.');}else notify('Order cancelled',`${order.id} was cancelled.`);}catch{alert('Could not reach the server. Check that Apache and MySQL are running in XAMPP.');}loadOrders();});acts.append(cancel);}
    card.append(acts);return card;
  }
  function emptyMessage(title,desc,withButton=false){const el=node('div','client-order-empty');el.append(node('h3','',title),node('p','',desc));if(withButton){const a=node('a','next-button','Create Order →');a.href='#book';el.append(a);}return el;}
  function renderInto(id,orders,title,desc,link){const box=$(id);box.replaceChildren();if(!orders.length){box.append(emptyMessage(title,desc,link));return;}orders.forEach(o=>box.append(orderCard(o,id==='client-history-orders')));}
  function renderAll(){const orders=orderList().slice().sort((a,b)=>new Date(b.createdAt)-new Date(a.createdAt));const active=orders.filter(o=>!statesDone.has(o.status));const history=orders.filter(o=>statesDone.has(o.status));$('metric-total').textContent=String(orders.length);$('metric-active').textContent=String(active.length);$('metric-completed').textContent=String(history.filter(o=>o.status==='Completed').length);renderInto('client-recent-orders',orders.slice(0,3),'No orders yet','Your most recent deliveries will appear here.',true);
    const q=$('client-order-search').value.trim().toLowerCase(),filter=$('client-order-filter').value;renderInto('client-active-orders',active.filter(o=>(filter==='all'||o.status===filter)&&(!q||(o.id+' '+o.pickup+' '+o.dropoff).toLowerCase().includes(q))),'No active orders','Create your first delivery to start tracking.',true);
    renderInto('client-history-orders',history,'No history yet','Completed or cancelled orders will appear here.',false);
  }
  $('client-order-search').addEventListener('input',renderAll);$('client-order-filter').addEventListener('change',renderAll);
  function showView(){const name=location.hash.slice(1)||'home';const allowed=new Set(['home','book','orders','history','profile']);const selected=allowed.has(name)?name:'home';document.querySelectorAll('[data-client-view]').forEach(p=>p.hidden=p.dataset.clientView!==selected);document.querySelectorAll('a[data-route]').forEach(a=>{if(a.dataset.route===selected)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});document.querySelectorAll('.nav-dropdown').forEach(d=>d.open=false);if(selected==='book')setTimeout(()=>{initializeMap();if(map)map.invalidateSize();refreshMap();},35);renderAll();}
  addEventListener('hashchange',()=>{showView();window.scrollTo(0,0);});
  // Sprint 2: as categorias de produto vêm da base de dados (backend/api/categories.php), não do código.
  // A lista de reserva só é usada se o servidor não responder.
  const fallbackCategories=[{id:1,name:'Clothing and textiles'},{id:2,name:'Books and documents'},{id:3,name:'Household goods'},{id:4,name:'Sports and leisure'},{id:5,name:'Components and industrial products'},{id:6,name:'Perishables and food'},{id:7,name:'Other'},{id:8,name:'Electronics'}];
  let categories=fallbackCategories;
  const categoryName=id=>categories.find(c=>String(c.id)===String(id))?.name||'Other';
  async function loadCategories(){try{const response=await fetch('backend/api/categories.php',{cache:'no-store'}),data=await response.json();const valid=response.ok&&data.ok&&Array.isArray(data.categories)?data.categories.filter(c=>Number.isInteger(c.category_id)&&typeof c.name==='string'&&c.name.trim()):[];if(valid.length)categories=valid.map(c=>({id:c.category_id,name:c.name}));}catch{}}
  // Product rows: quantity, per-item weight and volume support multi-product bookings.
  const products=$('client-products');let productNo=0;
  function addProduct(value={}){productNo++;const id=productNo,row=node('fieldset','client-product-row');row.dataset.product=id;const legend=node('legend','sr-only',`Product ${id}`);const top=node('div','client-product-heading'),title=node('strong','',`Product ${id}`),remove=node('button','client-remove-product','Remove');remove.type='button';remove.disabled=products.children.length===0;remove.addEventListener('click',()=>{row.remove();updateProducts();updateOrderPrice();});top.append(title,remove);
    const grid=node('div','form-grid');const definitions=[{label:'Description *',name:'description',tag:'input',attrs:{placeholder:'e.g. Electronic components',required:true,minlength:2},value:value.description||''},{label:'Category *',name:'category',tag:'select',options:categories,value:value.category_id||categories[0]?.id||''},{label:'Quantity *',name:'quantity',tag:'input',attrs:{type:'number',min:1,step:1,required:true},value:value.quantity||1},{label:'Weight per item (kg) *',name:'weight',tag:'input',attrs:{type:'number',min:0.001,step:'any',required:true},value:value.weight||''},{label:'Volume per item (m³) *',name:'volume',tag:'input',attrs:{type:'number',min:0.000001,step:'any',required:true},value:value.volume||''}];
    for(const def of definitions){const group=node('div','form-group'+(def.name==='description'?' full-width':'')),label=node('label','',def.label),field=document.createElement(def.tag);field.name=def.name;field.id=`prod-${id}-${def.name}`;label.htmlFor=field.id;if(def.options)def.options.forEach(opt=>{const option=node('option','',opt.name);option.value=String(opt.id);field.append(option);});if(def.attrs)Object.entries(def.attrs).forEach(([key,val])=>{if(key==='required')field.required=val;else field.setAttribute(key,String(val));});field.value=def.value;field.addEventListener('input',()=>{updateProducts();updateOrderPrice();});group.append(label,field);grid.append(group);}
    row.append(legend,top,grid);products.append(row);updateProducts();return row;
  }
  function productItems(){return [...products.querySelectorAll('.client-product-row')].map(row=>Object.fromEntries([...row.querySelectorAll('input,select')].map(el=>[el.name,el.value]))).map(o=>({...o,category_id:toNumber(o.category),category:categoryName(o.category),quantity:toNumber(o.quantity),weight:toNumber(o.weight),volume:toNumber(o.volume)}));}
  function updateProducts(){const p=productItems(),weight=p.reduce((sum,x)=>sum+(Number.isFinite(x.weight)&&Number.isFinite(x.quantity)?x.weight*x.quantity:0),0),volume=p.reduce((sum,x)=>sum+(Number.isFinite(x.volume)&&Number.isFinite(x.quantity)?x.volume*x.quantity:0),0);$('client-total-weight').textContent=`${fmt(weight,3)} kg`;$('client-total-volume').textContent=`${fmt(volume,4)} m³`;const children=[...products.children];children.forEach((row,i)=>{row.querySelector('.client-product-heading strong').textContent=`Product ${i+1}`;row.querySelector('.client-remove-product').disabled=children.length===1;});return {weight,volume};}
  $('client-add-product').addEventListener('click',()=>addProduct());loadCategories().finally(()=>{if(!products.children.length)addProduct();});
  // Interactive Leaflet OpenStreetMap with OSRM road routing.
  let map=null,originMarker=null,destMarker=null,sampleMarker=null,roadRoute=null,routeController=null,routeTimer=null,routeRequestId=0;
  const sampleMapLocation=[41.1779,-8.5981];
  const coordIds=['origin-lat','origin-lng','dest-lat','dest-lng'];
  function coordValues(){const arr=coordIds.map(id=>$(id).value.trim());if(arr.some(v=>v===''))return null;const numbers=arr.map(Number);if(numbers.some(x=>!Number.isFinite(x)))return null;const [a,b,c,d]=numbers;if(Math.abs(a)>90||Math.abs(c)>90||Math.abs(b)>180||Math.abs(d)>180)return null;return {origin:[a,b],dest:[c,d]};}
  const demoRates=Object.freeze({base:5,perKm:0.65,perKg:0.20,perM3:8,priority:1.30});
  // Sprint 2: o preço é calculado no SERVIDOR (backend/api/orders.php?action=quote) com a fórmula do enunciado:
  // taxa base + distância por estrada (OSRM) × preço/km + MAX(peso real, volume × 200) × preço/kg
  let quoteTimer=null,quoteRequest=0;
  function orderPayload(){const coords=coordValues();return {origin_lat:coords?.origin[0],origin_lng:coords?.origin[1],dest_lat:coords?.dest[0],dest_lng:coords?.dest[1],products:productItems(),service_type:$('client-order-service').value};}
  function readyForQuote(){const items=productItems();return !!coordValues()&&items.length>0&&items.every(x=>x.quantity>=1&&Number.isInteger(x.quantity)&&x.weight>0&&x.volume>0);}
  function updateOrderPrice(){const output=$('client-order-price'),note=$('client-order-price-note');clearTimeout(quoteTimer);const request=++quoteRequest;if(!readyForQuote()){output.textContent='—';note.textContent='Complete the pickup and destination points and the product details to calculate the price.';return;}output.textContent='…';note.textContent='Calculating the price on the server…';quoteTimer=setTimeout(async()=>{try{const response=await fetch('backend/api/orders.php?action=quote',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(orderPayload())}),q=await response.json();if(request!==quoteRequest)return;if(!response.ok||!q.ok){output.textContent='—';note.textContent=q.error||'Could not calculate the price.';return;}output.textContent=euro(q.price);note.textContent=
          'Chargeable weight = MAX('+fmt(q.total_weight_kg,3)+' kg, '+fmt(q.total_volume_m3,4)+' m³ × 200) = '+fmt(q.chargeable_weight_kg,3)+' kg.\n'+
          'Base price = '+euro(q.fee_base)+' + ('+fmt(q.distance_km)+' road km via OSRM × '+euro(q.rate_km)+'/km) + ('+fmt(q.chargeable_weight_kg,3)+' chargeable kg × '+euro(q.rate_kg)+'/kg) = '+euro(q.standard_price)+'.\n'+
          (q.service_type==='express'?'Express × '+fmt(q.service_multiplier)+' (+'+fmt((q.service_multiplier-1)*100)+'%)':'Standard × 1.0')+' → '+euro(q.price)+'.';}catch{if(request===quoteRequest){output.textContent='—';note.textContent='Could not reach the server to calculate the price.';}}},400);}
  setInterval(()=>{if(!document.hidden&&!document.querySelector('[data-client-view="book"]').hidden&&readyForQuote())updateOrderPrice();},30000);
  const pickupPointForProfile=()=>{const city=(profile.city||'').trim(),postal=(profile.postal||'').replace(/\D/g,''),normalized=city.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();const points=[{name:'Porto Centro Pickup Point',cities:['porto'],prefixes:['4000','4050','4100','4150']},{name:'Matosinhos Pickup Point',cities:['matosinhos'],prefixes:['4450','4460']},{name:'Maia Pickup Point',cities:['maia'],prefixes:['4470']},{name:'Gaia Central Pickup Point',cities:['gaia','vila nova de gaia'],prefixes:['4400','4410','4430']},{name:'Lisboa Centro Pickup Point',cities:['lisboa','lisbon'],prefixes:['1000','1050','1100','1150','1200','1300']},{name:'Coimbra Centro Pickup Point',cities:['coimbra'],prefixes:['3000','3030']},{name:'Braga Centro Pickup Point',cities:['braga'],prefixes:['4700']}];const point=points.find(item=>item.cities.includes(normalized))||points.find(item=>item.prefixes.some(prefix=>postal.startsWith(prefix)));return point?`${point.name} (nearest pickup point for ${city||postal})`:`Pickup Point near ${city||postal||'your registered area'}`;};
  function demoAttemptOrder(){const pickupPoint=pickupPointForProfile();return {id:'ORD-ATTEMPT-001',demoExample:true,client:profile.name,ownerEmail:profile.email,origin:'Porto',destination:profile.city||'Porto',pickup:'FEUP, Rua Dr. Roberto Frias, Porto',dropoff:[profile.address,profile.postal,profile.city].filter(Boolean).join(', '),products:[{quantity:1,description:'Parcel',category:'Other'}],cargo:'Parcel',weight:1,volume:0.1,vehicle:'Vehicle',date:localDay(),service:'Standard',status:'Delivery attempt unsuccessful',createdAt:demoAttemptTimestamp(0),originLat:null,originLng:null,destLat:null,destLng:null,pickupPoint,timeline:[{status:'Initiated',date:demoAttemptTimestamp(0)},{status:'Accepted',date:demoAttemptTimestamp(10)},{status:'Picked up',date:demoAttemptTimestamp(20)},{status:'In transit',date:demoAttemptTimestamp(40)},{status:'Out for delivery',date:demoAttemptTimestamp(55)},{status:'Delivery attempt unsuccessful',date:demoAttemptTimestamp(60),reason:'No one was home',pickupPoint}]};}
  function demoCompletedOrder(){const start=Date.now()-24*60*60*1000,timestamp=minutes=>new Date(start+minutes*60*1000).toISOString(),dropoff=[profile.address,profile.postal,profile.city].filter(Boolean).join(', ');return {id:'ORD-COMPLETE-001',client:profile.name,ownerEmail:profile.email,origin:'Porto',destination:profile.city||'Porto',pickup:'FEUP, Rua Dr. Roberto Frias, Porto',dropoff,products:[{quantity:1,description:'Parcel',category:'Other'}],cargo:'Parcel',weight:1,volume:0.1,vehicle:'Van 04',courier:'Miguel Santos',date:timestamp(120).slice(0,10),service:'Standard',status:'Completed',createdAt:timestamp(0),originLat:null,originLng:null,destLat:null,destLng:null,timeline:[{status:'Initiated',date:timestamp(0)},{status:'Accepted',date:timestamp(15)},{status:'Picked up',date:timestamp(40)},{status:'In transit',date:timestamp(75)},{status:'Out for delivery',date:timestamp(100)},{status:'Completed',date:timestamp(120)}]};}
  const addressLookupCache=new Map();
  const addressPickers=[
    {input:$('pickup-address'),list:$('pickup-address-suggestions'),status:$('pickup-address-status'),latitude:$('origin-lat'),longitude:$('origin-lng'),timer:null,controller:null,version:0,results:[],selected:null},
    {input:$('dropoff-address'),list:$('dropoff-address-suggestions'),status:$('dropoff-address-status'),latitude:$('dest-lat'),longitude:$('dest-lng'),timer:null,controller:null,version:0,results:[],selected:null}
  ];
  function closeAddressSuggestions(picker){picker.list.hidden=true;picker.input.setAttribute('aria-expanded','false');picker.input.removeAttribute('aria-activedescendant');picker.active=-1;}
  function showAddressSuggestions(picker){if(!picker.results.length||picker.selected)return;picker.list.hidden=false;picker.input.setAttribute('aria-expanded','true');}
  function activateAddressSuggestion(picker,index){picker.active=index;Array.from(picker.list.children).forEach((option,i)=>option.setAttribute('aria-selected',String(i===index)));if(index>=0){const option=picker.list.children[index];picker.input.setAttribute('aria-activedescendant',option.id);option.scrollIntoView({block:'nearest'});}}
  function stopAddressLookup(picker){clearTimeout(picker.timer);picker.controller?.abort();picker.controller=null;picker.version++;}
  function applyAddressSelection(picker,place){stopAddressLookup(picker);picker.selected=place;picker.results=[];picker.list.replaceChildren();closeAddressSuggestions(picker);picker.input.value=place.label;picker.latitude.value=place.latitude.toFixed(6);picker.longitude.value=place.longitude.toFixed(6);picker.status.textContent=`Coordinates filled: ${picker.latitude.value}, ${picker.longitude.value}. Confirm the exact point on the map.`;refreshMap();updateOrderPrice();}
  function renderAddressSuggestions(picker){
    picker.list.replaceChildren(...picker.results.map((place,index)=>{
      const option=node('button');option.type='button';option.tabIndex=-1;option.id=`${picker.input.id}-option-${index}`;option.setAttribute('role','option');option.setAttribute('aria-selected','false');
      option.append(node('span','',place.label),node('small','',`${place.latitude.toFixed(6)}, ${place.longitude.toFixed(6)}${place.match_type?' / '+place.match_type:''}`));
      option.addEventListener('pointerdown',event=>event.preventDefault());
      option.addEventListener('click',()=>applyAddressSelection(picker,place));return option;
    }));
    picker.active=-1;if(document.activeElement===picker.input)showAddressSuggestions(picker);
  }
  async function searchAddress(picker,query,version){
    const controller=new AbortController();picker.controller=controller;const timeout=setTimeout(()=>controller.abort(),10000);
    try{
      const key=query.toLocaleLowerCase('pt-PT');let places=addressLookupCache.get(key);
      if(!places){const params=new URLSearchParams({q:query}),response=await fetch(`backend/api/addresses.php?${params}`,{signal:controller.signal,cache:'no-store'});const data=await response.json();if(!response.ok||!data.ok||!Array.isArray(data.places))throw new Error(data.error||'Address lookup service unavailable');places=data.places.filter(place=>typeof place.label==='string'&&Number.isFinite(place.latitude)&&Number.isFinite(place.longitude)&&Math.abs(place.latitude)<=90&&Math.abs(place.longitude)<=180);if(places.length)addressLookupCache.set(key,places);if(addressLookupCache.size>100)addressLookupCache.delete(addressLookupCache.keys().next().value);}
      if(version!==picker.version)return;picker.results=places;renderAddressSuggestions(picker);picker.status.textContent=places.length?`${places.length} suggestions. Click an address or use the arrow keys and Enter. Add a street, door number and city to refine the search.`:'No Portuguese addresses found. Try a more complete address or select a point on the map.';
    }catch(error){if(version!==picker.version)return;picker.results=[];picker.list.replaceChildren();closeAddressSuggestions(picker);picker.status.textContent='Address services are temporarily unavailable. Edit the address to retry, select a point on the map or enter GPS coordinates manually.';}
    finally{clearTimeout(timeout);if(picker.controller===controller)picker.controller=null;}
  }
  function handleAddressInput(picker){
    stopAddressLookup(picker);picker.selected=null;picker.results=[];picker.list.replaceChildren();closeAddressSuggestions(picker);picker.latitude.value='';picker.longitude.value='';refreshMap();updateOrderPrice();
    const query=picker.input.value.trim();if(query.length<3){picker.status.textContent='Type at least 3 characters and select a suggestion to fill the coordinates.';return;}
    const version=picker.version;picker.status.textContent='Searching Portuguese addresses...';picker.timer=setTimeout(()=>searchAddress(picker,query,version),250);
  }
  function resetAddressLookups(message='Type at least 3 characters and select a suggestion to fill the coordinates.'){
    addressPickers.forEach(picker=>{stopAddressLookup(picker);picker.results=[];picker.selected=null;picker.list.replaceChildren();closeAddressSuggestions(picker);picker.status.textContent=message;});
  }
  addressPickers.forEach(picker=>{
    picker.active=-1;
    picker.input.addEventListener('input',()=>handleAddressInput(picker));
    picker.input.addEventListener('focus',()=>showAddressSuggestions(picker));
    picker.input.addEventListener('blur',()=>closeAddressSuggestions(picker));
    picker.input.addEventListener('keydown',event=>{
      if(event.key==='Escape'){closeAddressSuggestions(picker);return;}
      if((event.key==='ArrowDown'||event.key==='ArrowUp')&&picker.results.length){event.preventDefault();showAddressSuggestions(picker);activateAddressSuggestion(picker,(picker.active+(event.key==='ArrowDown'?1:picker.active<0?0:-1)+picker.results.length)%picker.results.length);}
      else if(event.key==='Enter'&&!picker.list.hidden&&picker.results.length){event.preventDefault();applyAddressSelection(picker,picker.results[picker.active>=0?picker.active:0]);}
    });
  });
  function initializeMap(){if(map||!window.L){if(!window.L)$('client-map-status').textContent='Map library unavailable. Check your Internet connection. GPS inputs still work.';return;}map=L.map('client-order-map').setView(sampleMapLocation,14);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap contributors'}).addTo(map);map.on('click',e=>{const kind=document.querySelector('input[name="map-target"]:checked')?.value||'origin';$(kind==='origin'?'origin-lat':'dest-lat').value=e.latlng.lat.toFixed(6);$(kind==='origin'?'origin-lng':'dest-lng').value=e.latlng.lng.toFixed(6);refreshMap();updateOrderPrice();});refreshMap();}
  function refreshMap(){
    if(!map)return;
    clearTimeout(routeTimer);routeTimer=null;
    if(routeController){routeController.abort();routeController=null;}
    const requestId=++routeRequestId;
    for(const layer of [originMarker,destMarker,sampleMarker,roadRoute])if(layer)map.removeLayer(layer);
    originMarker=destMarker=sampleMarker=roadRoute=null;
    const getPair=(latitudeId,longitudeId)=>{const latitude=$(latitudeId).value.trim(),longitude=$(longitudeId).value.trim();if(!latitude||!longitude)return null;const lat=Number(latitude),lng=Number(longitude);return Number.isFinite(lat)&&Number.isFinite(lng)&&Math.abs(lat)<=90&&Math.abs(lng)<=180?[lat,lng]:null;};
    const origin=getPair('origin-lat','origin-lng'),dest=getPair('dest-lat','dest-lng'),status=$('client-map-status');
    if(origin)originMarker=L.marker(origin).addTo(map).bindPopup('Pickup / Origin');
    if(dest)destMarker=L.marker(dest).addTo(map).bindPopup('Delivery / Destination');
    if(origin&&dest){
      map.fitBounds(L.latLngBounds([origin,dest]).pad(.28),{maxZoom:14});
      status.textContent='Calculating the road route…';
      routeTimer=setTimeout(()=>drawRoadRoute(origin,dest,requestId),300);
    }else if(origin||dest){
      map.setView(origin||dest,13);
      status.textContent='Enter valid pickup and destination coordinates to display the road route.';
    }else{
      sampleMarker=L.marker(sampleMapLocation).addTo(map).bindPopup('Select pickup and destination points');
      map.setView(sampleMapLocation,14);
      status.textContent='Select both pickup and destination coordinates to display the road route.';
    }
  }
  async function drawRoadRoute(origin,dest,requestId){
    const controller=new AbortController();routeController=controller;
    let timedOut=false;
    const timeout=setTimeout(()=>{timedOut=true;controller.abort();},15000);
    try{
      const points=[origin,dest].map(([lat,lng])=>`${lng},${lat}`).join(';');
      const response=await fetch(`https://router.project-osrm.org/route/v1/driving/${points}?overview=full&geometries=geojson&steps=false`,{signal:controller.signal,credentials:'omit'});
      if(response.status===429)throw new Error('The road route service is busy. Please try again shortly.');
      if(!response.ok)throw new Error('The road route service is temporarily unavailable.');
      const data=await response.json(),route=data.routes?.[0],coordinates=route?.geometry?.coordinates;
      const validCoordinate=point=>Array.isArray(point)&&point.length===2&&point.every(Number.isFinite)&&Math.abs(point[0])<=180&&Math.abs(point[1])<=90;
      if(data.code!=='Ok'||route?.geometry?.type!=='LineString'||!Array.isArray(coordinates)||coordinates.length<2||!coordinates.every(validCoordinate))throw new Error('No road route was found for these locations.');
      if(requestId!==routeRequestId)return;
      roadRoute=L.polyline(coordinates.map(([lng,lat])=>[lat,lng]),{color:'#13866d',weight:5,opacity:.9}).addTo(map);
      map.fitBounds(roadRoute.getBounds().pad(.28),{maxZoom:14});
      $('client-map-status').textContent='';
    }catch(error){
      if(requestId!==routeRequestId)return;
      $('client-map-status').textContent=timedOut?'The road route request timed out. Please try again.':error.message||'Could not load the road route. Check your connection and try again.';
    }finally{
      clearTimeout(timeout);
      if(routeController===controller)routeController=null;
    }
  }
  coordIds.forEach(id=>$(id).addEventListener('input',()=>{refreshMap();updateOrderPrice();}));
  const expressService=()=>['priority','express'].includes($('client-order-service').value.toLowerCase());
  function updateServiceTiming(){
    const express=expressService();
    $('client-pickup-group').hidden=false;$('client-pickup-at').disabled=false;$('client-pickup-at').required=true;
    $('client-service-timing').textContent='Choose a pickup date and time for either service. Express can also be booked in advance, for example for next week.';
  }
  $('client-order-service').addEventListener('change',()=>{updateOrderPrice();updateServiceTiming();});
  updateServiceTiming();
  updateOrderPrice();
  const orderForm=$('client-order-form');
  function updatePaymentDetails(form=orderForm){
    const method=form.querySelector('input[name="client-payment-method"]:checked')?.value;
    for(const group of form.querySelectorAll('[data-payment-group]')){
      const active=group.dataset.paymentGroup===method;group.hidden=!active;
      group.querySelectorAll('input').forEach(input=>{input.disabled=!active;input.required=active;input.setCustomValidity('');if(!active)input.value='';});
    }
  }
  function paymentReference(form){
    const method=form.querySelector('input[name="client-payment-method"]:checked')?.value;
    const field=key=>form.querySelector('[data-payment-detail="'+key+'"]');
    for(const input of form.querySelectorAll('[data-payment-detail]'))input.setCustomValidity('');
    if(method==='card'){
      const match=/^(0[1-9]|1[0-2])\/([0-9]{2})$/.exec(field('expiry').value),now=new Date();
      if(match&&(2000+Number(match[2])<now.getFullYear()||(2000+Number(match[2])===now.getFullYear()&&Number(match[1])<now.getMonth()+1)))field('expiry').setCustomValidity('This card has expired.');
      if(!field('holder').value.trim())field('holder').setCustomValidity('Enter the cardholder name.');
    }
    for(const input of form.querySelectorAll('input[required]'))if(!input.checkValidity()){input.reportValidity();return null;}
    if(method==='paypal')return {email:field('paypal_email').value.trim()};
    if(!['mbway','card'].includes(method))return null;
    return {last_four:field(method==='card'?'number':'phone').value.replace(/\D/g,'').slice(-4)};
  }
  function openPaymentForm(order){
    const dialog=document.createElement('dialog');dialog.className='courier-dialog compact-dialog';
    const form=document.createElement('form');form.noValidate=true;
    form.append(node('h2','', 'Pay ORD-'+order.orderId));
    form.append(orderForm.querySelector('.client-payment-method').cloneNode(true),$('payment-redirect-info').cloneNode(true));
    // Cloned controls need unique ids so labels and accessibility stay associated.
    form.querySelectorAll('[id]').forEach(element=>{const old=element.id;element.id='retry-'+old;form.querySelectorAll('label[for="'+old+'"]').forEach(label=>label.htmlFor=element.id);});
    form.querySelector('[aria-labelledby]')?.setAttribute('aria-labelledby','retry-payment-redirect-title');
    form.querySelectorAll('[data-payment-detail]').forEach(input=>input.value='');
    form.querySelectorAll('input[name="client-payment-method"]').forEach(radio=>{radio.checked=radio.value===order.paymentMethod;radio.addEventListener('change',()=>updatePaymentDetails(form));});
    const actions=node('div','client-form-actions'),cancel=node('button','back-button','Cancel'),submit=node('button','submit-button','Continue to payment');cancel.type='button';submit.type='submit';
    cancel.addEventListener('click',()=>dialog.close());actions.append(cancel,submit);form.append(actions);dialog.append(form);document.body.append(dialog);
    dialog.addEventListener('close',()=>{form.reset();dialog.remove();});
    form.addEventListener('input',event=>event.target.setCustomValidity?.(''));
    form.addEventListener('submit',async event=>{event.preventDefault();const details=paymentReference(form);if(!details)return;submit.disabled=true;const method=form.querySelector('input[name="client-payment-method"]:checked').value;form.querySelectorAll('[data-payment-detail]').forEach(input=>input.value='');try{if(await startPayment(order.orderId,method,details))dialog.close();}finally{submit.disabled=false;}});
    updatePaymentDetails(form);dialog.showModal();
  }
  orderForm.querySelectorAll('input[name="client-payment-method"]').forEach(radio=>radio.addEventListener('change',()=>updatePaymentDetails()));
  orderForm.addEventListener('input',event=>{if(event.target.matches('[data-payment-detail]'))event.target.setCustomValidity('');});
  updatePaymentDetails();
  function checkControl(field){field.removeAttribute('aria-invalid');if(!field.checkValidity()){field.setAttribute('aria-invalid','true');field.focus();return false;}return true;}
  orderForm.addEventListener('submit',async event=>{
    event.preventDefault();const feedback=$('client-order-feedback');feedback.textContent='';
    const paymentDetails=paymentReference(orderForm);if(!paymentDetails){feedback.textContent='Please check your payment details.';return;}
    for(const el of [ ...orderForm.querySelectorAll('input[required],select[required]')])if(!checkControl(el)){feedback.textContent='Please fill out all required fields with valid values.';return;}
    if(!coordValues()){feedback.textContent='Latitude must be between −90 and 90 and longitude between −180 and 180.';$('origin-lat').focus();return;}
    const items=productItems();if(items.length===0||items.some(x=>!x.description.trim()||!(x.quantity>=1&&Number.isInteger(x.quantity))||!(x.weight>0&&x.volume>0))){feedback.textContent='At least one valid product is required. Each product needs a description, quantity, weight and volume.';return;}
    // Sprint 2: a encomenda é gravada na base de dados; o preço é calculado de novo no servidor (nunca é enviado pelo browser)
    const paymentMethod=orderForm.querySelector('input[name="client-payment-method"]:checked')?.value;if(!paymentMethod){feedback.textContent='Select MB WAY, Card or PayPal.';return;}
    const body={...orderPayload(),pickup_address:$('pickup-address').value.trim(),dropoff_address:$('dropoff-address').value.trim(),pickup_at:$('client-pickup-at').value,service_type:$('client-order-service').value,notes:$('client-order-notes').value.trim()};
    const submitButton=orderForm.querySelector('button[type="submit"]');if(submitButton)submitButton.disabled=true;feedback.textContent='Saving your order…';
    try{const response=await fetch('backend/api/orders.php?action=create',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}),data=await response.json();if(!response.ok||!data.ok){feedback.textContent=data.error||'Could not save this order.';return;}
            notify('New order submitted',`ORD-${data.order_id} was saved (${euro(data.price)}). Opening the payment page…`);
      orderForm.reset();products.replaceChildren();productNo=0;addProduct();refreshMap();updateOrderPrice();
      if(await startPayment(data.order_id,paymentMethod,paymentDetails))return;
      await loadOrders();location.hash='orders';
    }catch{feedback.textContent='Could not reach the server. Check that Apache and MySQL are running in XAMPP.';}finally{if(submitButton)submitButton.disabled=false;}
  });
  orderForm.addEventListener('reset',()=>{setTimeout(()=>{products.replaceChildren();productNo=0;addProduct();resetAddressLookups();updateServiceTiming();updatePaymentDetails();refreshMap();updateOrderPrice();$('client-order-feedback').textContent='';},0);});
  const profileFields={'profile-name':'name','profile-email':'email','profile-phone':'phone','profile-address':'address','profile-postal':'postal','profile-city':'city'};
  function fillProfile(){Object.entries(profileFields).forEach(([id,key])=>$(id).value=profile[key]||'');}
  fillProfile();
  const profileForm=$('client-profile-form');
  setupAccountClosure(profileForm.parentElement,'client');
  addProfileFields(profileForm,[['nif','NIF'],['iban','IBAN'],['company_name','Company (business clients)'],['current_password','Current password','password'],['new_password','New password','password'],['confirm_password','Confirm password','password']]);
  function applyProfile(value){profile={...value,postal:value.postal_code||'',company:value.company_name||'',type:value.client_type};fillProfile();fillProfileExtras(profileForm,value);updateUser();}
  async function loadProfile(){try{const data=await profileRequest('me');applyProfile(data.profile);}catch(error){$('profile-feedback').textContent=error.message;}}
  profileForm.addEventListener('submit',async e=>{
    e.preventDefault();const feedback=$('profile-feedback');feedback.textContent='';
    for(const input of profileForm.querySelectorAll('input'))if((input.required||input.value)&&!checkControl(input)){feedback.textContent='Please check your details.';return;}
    const payload={...profileExtraData(profileForm)};Object.entries(profileFields).forEach(([id,key])=>payload[key]=$(id).value.trim());
    const save=profileForm.querySelector('[type="submit"]');save.disabled=true;
    try{const data=await profileRequest('update',payload);applyProfile(data.profile);renderAll();feedback.textContent='Profile saved to the database.';}
    catch(error){feedback.textContent=error.message;}finally{save.disabled=false;}
  });
  loadProfile();
  addEventListener('hashchange',()=>{if(location.hash==='#profile')loadProfile();});
  function onExternalUpdate(){loadOrders();}
  addEventListener('storage',event=>{if(event.key===ORDER_KEY)onExternalUpdate();});
  addEventListener('pageshow',onExternalUpdate);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)onExternalUpdate();});
  showView();handlePaymentReturn();
})();
