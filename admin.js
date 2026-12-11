// Sprint 2: só mostra o painel a quem tem sessão de admin no servidor
document.documentElement.style.visibility = 'hidden';
fetch('backend/api/auth.php?action=me')
  .then(response => response.json())
  .then(data => {
    if (!data.ok || data.user.role !== 'admin') {
      window.location.replace('Login_Admin_HTML.html');
      return;
    }
    document.documentElement.style.visibility = '';
  })
  .catch(() => window.location.replace('Login_Admin_HTML.html'));

// Sprint 2: o logout termina também a sessão no servidor
document.addEventListener('click', async event => {
  const logout = event.target.closest('.btn-logout');
  if (!logout) return;
  event.preventDefault();
  try { await fetch('backend/api/auth.php?action=logout', { method: 'POST' }); } catch {}
  window.location.href = 'menu_administrative.html';
});

// --- STAFF RECORDS LOADED FROM MYSQL // FUNCIONÁRIOS ---
const employeesData = [];

// ID do funcionário atualmente selecionado no formulário
let currentEditingId = 1;

// --- NAVEGAÇÃO ENTRE SEPARADORES (TABS) ---
function switchTab(event, tabId) {
    if(tabId==='messages')window.internalMessaging?.refresh();
    if(tabId==='dashboard')window.refreshAdminDashboard?.();
    if (event && event.preventDefault) {
        event.preventDefault(); // Evita que a página salte para o topo com o #
    }

    // 1. Ocultar todas as secções de conteúdo
    const tabContents = document.querySelectorAll('.tab-content');
    tabContents.forEach(content => {
        content.classList.remove('active');
        content.style.display = 'none'; // Garante que fica escondido via estilo direto
    });

    // 2. Remover a classe ativa de todos os botões da sidebar
    const navItems = document.querySelectorAll('.sidebar-nav .nav-item');
    navItems.forEach(item => {
        item.classList.remove('active');
    });

    // 3. Mostrar a secção pretendida
    const targetSection = document.getElementById(tabId);
    if (targetSection) {
        targetSection.classList.add('active');
        targetSection.style.display = 'block'; // Força a exibição da secção
    } else {
        console.error('Section not found for ID:', tabId);
    }

    // 4. Marcar o botão clicado como ativo
    if (event && event.currentTarget) {
        event.currentTarget.classList.add('active');
    } else {
        const activeLink = document.querySelector(`.sidebar-nav a[href="#${tabId}"]`);
        if (activeLink) activeLink.classList.add('active');
    }
}
function getStaffPhotoUrl(emp) {
    if(emp.customPhoto)return emp.customPhoto;
    const initials=emp.name.split(/\s+/).filter(Boolean).map(part=>part[0]).slice(0,2).join('').replace(/[&<>]/g,'');
    return 'data:image/svg+xml;charset=utf-8,'+encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="80" height="100"><rect width="100%" height="100%" fill="#083e43"/><text x="50%" y="55%" fill="#b9e6d2" text-anchor="middle" font-size="26">${initials}</text></svg>`);
}
function staffEmployee(s){
    return {id:Number(s.staff_id),userId:Number(s.user_id),empCode:'#EMP-'+String(s.staff_id).padStart(3,'0'),name:s.name,email:s.email,phone:s.phone||'',nif:s.nif||'',nss:s.nss||'',dob:s.birth_date||'',role:s.job_title||'Staff',department:s.department||'',isLead:!!Number(s.is_department_lead),salary:Number(s.monthly_salary)||0,iban:s.iban||'',contractType:s.contract_type||'',vacationDays:Number(s.annual_leave_days)||0,vacationTaken:Number(s.leave_days_taken)||0,vacationDates:s.leave_periods||'',customPhoto:s.photo_url?s.photo_url+'&v='+Date.now():null};
}
function renderOrganization(){
    const groups=document.querySelectorAll('#org-chart [data-department]');
    for(const group of groups){const members=employeesData.filter(emp=>emp.department===group.dataset.department).sort((a,b)=>Number(b.isLead)-Number(a.isLead)||a.name.localeCompare(b.name));group.querySelector('[data-dept-count]').textContent=members.length+' '+(members.length===1?'Employee':'Employees');const list=group.querySelector('.staff-org-list');list.replaceChildren();for(const emp of members){const item=document.createElement('li');item.className=emp.isLead?'lead':'';item.tabIndex=0;const code=document.createElement('span');code.className='emp-id';code.textContent=emp.empCode+(emp.isLead?' \u00b7 Lead':'');const name=document.createElement('strong');name.textContent=emp.name;const role=document.createElement('small');role.textContent=emp.role;item.append(code,name,role);item.addEventListener('click',()=>openStaffChat(emp.id));item.addEventListener('keydown',event=>{if(event.key==='Enter')item.click();});list.append(item);}}
}
async function previewUploadedPhoto(event){
    const file=event.target.files[0];if(!file)return;
    const box=document.getElementById('alert-box');
    try{if(file.size>5*1024*1024)throw Error('Choose an image up to 5 MB.');const body=new FormData();body.append('staff_id',currentEditingId);body.append('photo',file);const response=await fetch('backend/api/staff.php?action=photo',{method:'POST',body}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not save photo.');const emp=employeesData.find(e=>e.id===currentEditingId);if(emp){emp.customPhoto=data.staff.photo_url+'&v='+Date.now();const image=document.getElementById('emp-photo-preview');image.src=emp.customPhoto;image.style.display='block';document.getElementById('emp-photo-fallback').style.display='none';}renderEmployeesTable();box.className='alert-box success';box.textContent='Profile photo saved to the database.';}
    catch(error){box.className='alert-box error';box.textContent=error.message;}finally{box.style.display='block';event.target.value='';}
}

function loadEmployeeData(empId, scroll=false) {
    const emp = employeesData.find(e => e.id === empId);
    if (!emp) return;

    currentEditingId = empId;

    // Sincronizar o menu suspenso com o funcionário selecionado
    const dropdown = document.getElementById('select-employee-dropdown');
    if (dropdown) dropdown.value = empId;

    // Atualizar o badge do cargo
    const roleBadge = document.getElementById('editing-employee-role');
    if (roleBadge) roleBadge.innerText = emp.role;
    
    // Atualizar fotografia tipo passe e cabeçalho visual
    const photoImg = document.getElementById('emp-photo-preview');
    const photoFallback = document.getElementById('emp-photo-fallback');
    const bannerName = document.getElementById('emp-banner-name');
    const bannerCode = document.getElementById('emp-banner-code');

    if (bannerName) bannerName.innerText = emp.name;
    if (bannerCode) bannerCode.innerText = `${emp.empCode} · ${emp.role}`;

    if (photoFallback) {
        const initials = emp.name.split(' ').map(n => n[0]).slice(0, 2).join('');
        photoFallback.innerText = initials;
        photoFallback.style.display = 'none';
    }
    
    if (photoImg) {
        photoImg.style.display = 'block';
        photoImg.src = getStaffPhotoUrl(emp);
    }

    // Preencher campos do formulário
    document.getElementById('emp-name').value = emp.name;
    document.getElementById('emp-email').value = emp.email;
    document.getElementById('emp-phone').value = emp.phone;
    document.getElementById('emp-nif').value = emp.nif;
    document.getElementById('emp-nss').value = emp.nss;
    document.getElementById('emp-dob').value = emp.dob;
    
    document.getElementById('emp-role').value = emp.role;
    document.getElementById('emp-department').value=emp.department;
    document.getElementById('emp-lead').checked=emp.isLead;
    document.getElementById('emp-salary').value = (emp.salary===null?'':emp.salary.toFixed(2));
    document.getElementById('emp-iban').value = emp.iban;
    document.getElementById('emp-contract-type').value = emp.contractType;
    
    document.getElementById('emp-vacation-days').value = emp.vacationDays;
    document.getElementById('emp-vacation-taken').value = emp.vacationTaken;
    document.getElementById('emp-vacation-remaining').value = emp.vacationDays - emp.vacationTaken;
    document.getElementById('emp-vacation-dates').value = emp.vacationDates;

    // Limpar avisos antigos ao mudar de funcionário
    clearErrors();
    if(scroll)document.getElementById('employee-form').closest('.card').scrollIntoView({behavior:'smooth',block:'start'});
}

// --- CÁLCULO DINÂMICO DE FÉRIAS ---
function calculateRemainingVacation() {
    const totalDays = Number(document.getElementById('emp-vacation-days').value) || 0;
    let takenInput = document.getElementById('emp-vacation-taken');
    let takenDays = parseInt(takenInput.value) || 0;

    if (takenDays < 0) takenDays = 0;
    if (takenDays > totalDays) takenDays = totalDays;
    takenInput.value = takenDays;

    document.getElementById('emp-vacation-remaining').value = totalDays - takenDays;
}

// --- PESQUISA E FILTRAGEM DE FUNCIONÁRIOS ---
function filterEmployees() {
    const query = document.getElementById('employee-search').value.toLowerCase();
    const rows = document.querySelectorAll('#employees-table tbody tr');

    rows.forEach(row => {
        const text = row.innerText.toLowerCase();
        if (text.includes(query)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
        }
    });
}

// --- GESTÃO E APROVAÇÃO DE STAFF PENDENTE ---
let pendingStaffCount = 2;

function approveStaff(rowId, name) {
    if (confirm(`Are you sure you want to APPROVE the registration of "${name}"?`)) {
        removeStaffRow(rowId);
        alert(`Staff member "${name}" was approved successfully!`);
    }
}

function rejectStaff(rowId, name) {
    if (confirm(`Are you sure you want to REJECT the registration of "${name}"?`)) {
        removeStaffRow(rowId);
        alert(`The registration of "${name}" was rejected.`);
    }
}

function removeStaffRow(rowId) {
    const row = document.getElementById(`staff-row-${rowId}`);
    if (row) {
        row.remove();
        pendingStaffCount--;
        
        const badge = document.getElementById('pending-count');
        if (badge) badge.innerText = pendingStaffCount;
        
        if (pendingStaffCount === 0) {
            if (badge) badge.style.display = 'none';
            document.getElementById('staff-table').style.display = 'none';
            document.getElementById('no-staff-msg').style.display = 'block';
        }
    }
}

// --- VALIDAÇÃO E COMUNICADO DE GUARDAR FUNCIONÁRIO ---
async function validateAndSubmitEmployee(event) {
    event.preventDefault();
    
    const nameInput = document.getElementById('emp-name');
    const emailInput = document.getElementById('emp-email');
    const phoneInput = document.getElementById('emp-phone');
    const nifInput = document.getElementById('emp-nif');
    const salaryInput = document.getElementById('emp-salary');
    const alertBox = document.getElementById('alert-box');

    clearErrors();
    let isValid = true;

    // 1. Name
    if (nameInput.value.trim() === '') {
        showFieldError(nameInput, 'error-name', 'Name is required.');
        isValid = false;
    }

    // 2. Email
    const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    if (!emailPattern.test(emailInput.value.trim())) {
        showFieldError(emailInput, 'error-email', 'Enter a valid email address.');
        isValid = false;
    }

    // 3. Telefone
    const phonePattern = /^[0-9]{9}$/;
    if (!phonePattern.test(phoneInput.value.trim())) {
        showFieldError(phoneInput, 'error-phone', 'Must contain 9 digits.');
        isValid = false;
    }

    // 4. NIF
    const nifPattern = /^[0-9]{9}$/;
    if (!nifPattern.test(nifInput.value.trim())) {
        showFieldError(nifInput, 'error-nif', 'The tax number must contain 9 digits.');
        isValid = false;
    }

    // 5. Vencimento
    if (!Number.isFinite(Number(salaryInput.value)) || Number(salaryInput.value)<0) {
        showFieldError(salaryInput, 'error-salary', 'Enter a non-negative monthly salary.');
        isValid = false;
    }

    if (!isValid) {
        alertBox.className = 'alert-box error';
        alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Please correct the form errors before saving.';
        alertBox.style.display = 'block';
    } else {
        const save=document.querySelector('#employee-form [type="submit"]');save.disabled=true;
        const value=id=>document.getElementById(id).value.trim();
        const body={staff_id:Number(currentEditingId),name:value('emp-name'),email:value('emp-email'),phone:value('emp-phone'),nif:value('emp-nif'),nss:value('emp-nss'),birth_date:value('emp-dob'),job_title:value('emp-role'),department:value('emp-department'),is_department_lead:document.getElementById('emp-lead').checked,monthly_salary:Number(value('emp-salary')),iban:value('emp-iban'),contract_type:value('emp-contract-type'),annual_leave_days:Number(value('emp-vacation-days')),leave_days_taken:Number(value('emp-vacation-taken')),leave_periods:value('emp-vacation-dates')};
        try{
            const response=await fetch('backend/api/staff.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}),result=await response.json();
            if(!response.ok||!result.ok)throw Error(result.error||'Could not save employee information.');
            const index=employeesData.findIndex(emp=>emp.id===currentEditingId);if(index>=0)employeesData[index]=staffEmployee(result.staff);
            renderEmployeesTable();loadEmployeeData(currentEditingId);await window.refreshActiveStaff?.();window.refreshAdminDashboard?.();
            alertBox.className='alert-box success';alertBox.textContent='Employee information saved to the database.';
        }catch(error){alertBox.className='alert-box error';alertBox.textContent=error.message;}
        finally{save.disabled=false;alertBox.style.display='block';}

    }
}

function showFieldError(inputElem, errorSpanId, message) {
    inputElem.classList.add('input-error');
    const span = document.getElementById(errorSpanId);
    if (span) span.innerText = message;
}

function clearErrors() {
    const inputs = document.querySelectorAll('.form-group input');
    inputs.forEach(input => input.classList.remove('input-error'));

    const errorSpans = document.querySelectorAll('.error-text');
    errorSpans.forEach(span => span.innerText = '');

    const alertBox = document.getElementById('alert-box');
    if (alertBox) alertBox.style.display = 'none';
}

function openStaffChat(empId){const emp=employeesData.find(person=>person.id===empId);if(!emp)return;switchTab(null,'messages');window.internalMessaging?.select(emp.userId);document.getElementById('chat-input').focus();}
// Internal conversations: MySQL is the source of truth on both dashboards.
(function(){
    const root=document.getElementById('messages')||document.getElementById('view-messages');if(!root)return;
    const list=document.getElementById('chat-list'),area=document.getElementById('chat-messages-body'),input=document.getElementById('chat-input'),form=input.closest('form'),send=form.querySelector('button[type="submit"]')||form.querySelector('button');
    const feedback=document.createElement('p');feedback.className='profile-feedback';feedback.setAttribute('role','status');form.after(feedback);
    let contacts=[],me=0,selected=0,last=0,version=0,loading=false,sending=false,filter='',contactsBusy=false,pending=0;
    const earlier=document.createElement('button');earlier.type='button';earlier.className=root.id==='messages'?'btn-action edit':'btn btn-view';earlier.textContent='Load earlier messages';earlier.hidden=true;root.querySelector('.chat-header').append(earlier);
    const messages=new Map(),drafts=new Map();
    const visible=()=>!document.hidden&&root.classList.contains('active');
    const node=(tag,text,className)=>{const item=document.createElement(tag);if(text!==undefined)item.textContent=text;if(className)item.className=className;return item;};
    const time=value=>value?new Intl.DateTimeFormat('en-GB',{dateStyle:'short',timeStyle:'short'}).format(new Date(String(value).replace(' ','T'))):'';
    const role=person=>person.role==='admin'?'Administrator':person.job_title||'Staff';
    async function request(url,options){const response=await fetch(url,options),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load messages.');return data;}
    function renderContacts(){
        list.replaceChildren();let unread=0;
        for(const person of contacts){unread+=Number(person.unread_count)||0;if(![person.name,role(person)].join(' ').toLowerCase().includes(filter))continue;
            const item=node('li',undefined,'chat-item'+(Number(person.user_id)===selected?' active':'')+(Number(person.unread_count)>0?' unread':''));item.tabIndex=0;
            const avatar=node('span',person.name.split(/\s+/).filter(Boolean).map(part=>part[0]).slice(0,2).join(''),'chat-avatar'),info=node('div',undefined,'chat-info'),heading=node('div',undefined,'chat-name-row');heading.append(node('strong',person.name),node('small',Number(person.unread_count)>0?String(person.unread_count):''));info.append(heading,node('p',person.last_message||role(person),'chat-preview'));item.append(avatar,info);
            if(person.photo_url){const initials=avatar.textContent,image=node('img');image.alt=person.name;image.loading='lazy';image.addEventListener('error',()=>{avatar.textContent=initials;});image.src=person.photo_url;avatar.replaceChildren(image);}
            item.addEventListener('click',()=>select(Number(person.user_id)));item.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();item.click();}});list.append(item);
        }
        const badge=document.getElementById('unread-msg-count');if(badge){badge.textContent=String(unread);badge.hidden=unread===0;}
        if(!list.children.length)list.append(node('li','No contacts found.','chat-item'));
        const person=contacts.find(p=>Number(p.user_id)===selected);if(person){document.getElementById('chat-active-name').textContent=person.name;document.getElementById('chat-active-role').textContent=role(person);}
    }
    function renderMessages(){
        const bottom=area.scrollHeight-area.scrollTop-area.clientHeight<80;area.replaceChildren();
        if(!messages.size){const empty=node('div',undefined,'empty-state');empty.append(node('p',selected?'There are no messages yet. Write below to start the conversation.':'Choose an administrator or staff member to start a conversation.'));area.append(empty);}
        for(const message of [...messages.values()].sort((a,b)=>a.message_id-b.message_id)){
            const bubble=node('div',undefined,'message '+(Number(message.sender_user_id)===me?'outgoing':'incoming')),text=node('p',message.body);text.style.whiteSpace='pre-wrap';bubble.append(text,node('span',time(message.created_at),'msg-time'));area.append(bubble);
        }
        input.disabled=!selected;send.disabled=!selected||sending;if(bottom||last===0)area.scrollTop=area.scrollHeight;
    }
    async function loadMessages(){
        if(!selected||!visible()||loading)return;loading=true;const peer=selected,token=version,initial=last===0;
        try{const data=await request('backend/api/messages.php?action=conversation&user_id='+peer+'&after_id='+last,{cache:'no-store'});if(peer!==selected||token!==version)return;me=Number(data.user_id);if(initial)earlier.hidden=!data.has_earlier;for(const message of data.messages){messages.set(Number(message.message_id),message);last=Math.max(last,Number(message.message_id));}if(data.messages.length||!messages.size)renderMessages();feedback.textContent='';}
        catch(error){if(token===version)feedback.textContent=error.message;}finally{loading=false;if(peer!==selected)loadMessages();}
    }
    async function refreshContacts(){
        if(contactsBusy||document.hidden)return;contactsBusy=true;
        try{const data=await request('backend/api/messages.php',{cache:'no-store'});contacts=data.contacts;me=Number(data.user_id);if(selected&&!contacts.some(p=>Number(p.user_id)===selected)){selected=0;last=0;messages.clear();}renderContacts();if(pending&&contacts.some(p=>Number(p.user_id)===pending))await select(pending);else if(!selected&&contacts.length)await select(Number(contacts[0].user_id));}
        catch(error){feedback.textContent=error.message;}finally{contactsBusy=false;}
    }
    async function select(id){
        pending=id;if(!contacts.some(person=>Number(person.user_id)===id)){await refreshContacts();if(!contacts.some(person=>Number(person.user_id)===id))return;}
        pending=0;
        if(selected!==id){earlier.hidden=true;if(selected)drafts.set(selected,input.value);selected=id;version++;last=0;messages.clear();input.value=drafts.get(id)||'';renderMessages();}
        renderContacts();await loadMessages();
    }
    async function submit(event){
        event.preventDefault();const body=input.value.trim(),peer=selected;if(!body||!peer||sending)return;
        if(body.length>5000){feedback.textContent='Messages must contain at most 5000 characters.';return;}sending=true;send.disabled=true;feedback.textContent='Sending...';
        try{await request('backend/api/messages.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({recipient_user_id:peer,body})});drafts.delete(peer);if(selected===peer&&input.value.trim()===body)input.value='';await loadMessages();await refreshContacts();feedback.textContent='';}
        catch(error){feedback.textContent=error.message;}finally{sending=false;send.disabled=!selected;}
    }
    earlier.addEventListener('click',async()=>{
        if(!selected||!messages.size)return;const peer=selected,token=version,first=Math.min(...messages.keys()),height=area.scrollHeight;earlier.disabled=true;
        try{const data=await request('backend/api/messages.php?action=conversation&user_id='+peer+'&before_id='+first,{cache:'no-store'});if(peer!==selected||token!==version)return;for(const message of data.messages)messages.set(Number(message.message_id),message);earlier.hidden=!data.has_earlier;renderMessages();area.scrollTop=area.scrollHeight-height;}
        catch(error){feedback.textContent=error.message;}finally{earlier.disabled=false;}
    });
    window.internalMessaging={select,refresh:async()=>{await refreshContacts();await loadMessages();},send:submit,filter:value=>{filter=String(value).toLowerCase();renderContacts();}};
    window.sendMessage=submit;window.filterChats=window.internalMessaging.filter;
    input.maxLength=5000;renderMessages();refreshContacts();
    setInterval(()=>{if(!document.hidden){refreshContacts();loadMessages();}},4000);
})();

// --- RENDERIZAR TABELA PRINCIPAL DE FUNCIONÁRIOS COM FOTOS ---
function renderEmployeesTable() {
    const tableBody = document.getElementById('employees-table-body');
    if (!tableBody) return;

    tableBody.innerHTML = '';
    const count=document.getElementById('employee-list-count');if(count)count.textContent=employeesData.length;
    const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    employeesData.forEach(emp => {
        const formattedId = String(emp.id).padStart(3, '0');
        const photoPath = getStaffPhotoUrl(emp);

        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td style="text-align: center; vertical-align: middle; padding: 4px;">
                <img src="${photoPath}" alt="${esc(emp.name)}" style="width: 34px; height: 42px; object-fit: cover; border-radius: 4px; border: 1px solid #dce5df; display: block; margin: 0 auto;" onerror="this.src='https://ui-avatars.com/api/?name=${encodeURIComponent(emp.name)}&background=083e43&color=b9e6d2'">
            </td>
            <td><strong>${emp.empCode}</strong></td>
            <td>${esc(emp.name)}</td>
            <td>${esc(emp.role)}</td>
            <td>${esc(emp.nif||'?')}</td>
            <td>${emp.salary===null?'\u2014':emp.salary.toLocaleString('en-GB', { minimumFractionDigits: 2 })} €</td>
            <td><span class="badge-status approved">${emp.vacationDays===null?'\u2014':emp.vacationDays - emp.vacationTaken+' Days'}</span></td>
            <td>
                <button class="btn-action edit" onclick="switchTab(null, 'profile'); loadEmployeeData(${emp.id},true);">
                    <i class="fa-solid fa-pen-to-square"></i> View / Edit
                </button>
            </td>
        `;
        tableBody.appendChild(tr);
    });
}
// --- DADOS DINÂMICOS DO DASHBOARD OPERACIONAL & FINANCEIRO ---
let dashboardPeriod='month',dashboardBusy=false,dashboardQueued=false;
const dashboardMoney=value=>new Intl.NumberFormat('en-GB',{minimumFractionDigits:2,maximumFractionDigits:2}).format(Number(value)||0)+' \u20ac';
const dashboardPercent=value=>(Number(value)||0).toFixed(1)+'%';
function updateDashboardPeriod(period,btnElement){
    if(!['today','week','month'].includes(period))return;dashboardPeriod=period;
    document.querySelectorAll('.period-filter .filter-btn').forEach(button=>button.classList.remove('active'));btnElement?.classList.add('active');window.refreshAdminDashboard?.();
}
function syncPayrollKPI(){window.refreshAdminDashboard?.();}
window.refreshAdminDashboard=async function(){
    if(document.hidden)return;if(dashboardBusy){dashboardQueued=true;return;}dashboardBusy=true;
    const period=dashboardPeriod,feedback=document.getElementById('dashboard-feedback');
    try{
        const response=await fetch('backend/api/admin_metrics.php?period='+period,{cache:'no-store'}),data=await response.json();
        if(!response.ok||!data.ok)throw Error(data.error||'Could not load current dashboard metrics.');
        if(period!==dashboardPeriod){dashboardQueued=true;return;}
        const d=data.dashboard,c=d.core,f=d.financial;
        const put=(id,value)=>{const element=document.getElementById(id);if(element)element.textContent=value;};
        put('kpi-clients',c.active_clients);put('kpi-clients-trend',(c.clients_growth>0?'\u2191 +':c.clients_growth<0?'\u2193 ':'')+dashboardPercent(c.clients_growth)+' this month');
        put('kpi-couriers',c.couriers_on_duty);put('kpi-couriers-trend',dashboardPercent(c.courier_availability)+' availability');
        put('kpi-staff',c.staff_count);put('kpi-staff-trend',c.pending_staff+' pending approval');put('kpi-routes',c.orders_count);document.getElementById('kpi-routes').title=c.orders_count+' orders / '+c.routes_count+' routes in the selected period';put('kpi-routes-trend',dashboardPercent(c.on_time_percent)+' on time');
        put('fin-revenue',dashboardMoney(f.revenue));put('fin-revenue-trend',(f.revenue_growth>0?'\u2191 +':f.revenue_growth<0?'\u2193 ':'')+dashboardPercent(f.revenue_growth)+' vs. previous month');
        put('fin-ticket',dashboardMoney(f.average_order_value));put('fin-ticket-trend',(f.average_difference>=0?'+':'')+dashboardMoney(f.average_difference)+' vs. previous period');
        put('fin-payroll',dashboardMoney(f.payroll));put('fin-payroll-label','Staff Payroll ('+c.staff_count+')');put('fin-margin',dashboardPercent(f.net_margin));
        for(const [key,value] of Object.entries(d.statuses)){put('stat-'+key,dashboardPercent(value.percent));document.getElementById('bar-'+key).style.width=value.percent+'%';}
        const groups=document.querySelectorAll('#dashboard .fin-bar-group');
        d.months.forEach((month,index)=>{const group=groups[index];if(!group)return;group.querySelector('span').textContent=month.label;const bars=group.querySelectorAll('.f-bar');bars[0].style.height=month.revenue_height+'%';bars[1].style.height=month.costs_height+'%';bars[0].title=month.month+' Revenue: '+dashboardMoney(month.revenue);bars[1].title=month.month+' Costs: '+dashboardMoney(month.costs);group.setAttribute('aria-label',bars[0].title+'; '+bars[1].title);});
        put('financial-chart-note',d.notes.financial);
        const list=document.getElementById('dashboard-fleet-list');list.replaceChildren();
        for(const category of d.fleet.categories){const row=document.createElement('li'),label=document.createElement('span'),count=document.createElement('strong');label.textContent=category.type[0].toUpperCase()+category.type.slice(1);count.textContent=category.count;row.append(label,count);list.append(row);}
        const row=document.createElement('li'),label=document.createElement('span'),value=document.createElement('strong');row.className='highlight-stat';label.textContent='Overall Efficiency';value.textContent=dashboardPercent(d.fleet.efficiency);row.append(label,value);list.append(row);
        document.getElementById('dashboard').dataset.updatedAt=d.generated_at;feedback.hidden=true;
    }catch(error){feedback.textContent=error.message+' Displayed figures may be out of date.';feedback.hidden=false;}
    finally{dashboardBusy=false;if(dashboardQueued){dashboardQueued=false;window.refreshAdminDashboard();}}
};
window.refreshAdminDashboard();setInterval(window.refreshAdminDashboard,3000);
window.addEventListener('focus',window.refreshAdminDashboard);document.addEventListener('visibilitychange',()=>{if(!document.hidden)window.refreshAdminDashboard();});
// ==========================================================
// Sprint 2: STAFF APPROVALS LIGADO À BASE DE DADOS
// Substitui as linhas de exemplo da tabela #staff-table pelo staff pendente
// e envia a decisão (aprovar/rejeitar) para o servidor.
// ==========================================================
(() => {
    'use strict';

    const API = 'backend/api/auth.php';
    const table = document.getElementById('staff-table');
    const tbody = table ? table.querySelector('tbody') : null;
    if (!tbody) return;

    const badge = document.getElementById('pending-count');
    const emptyMsg = document.getElementById('no-staff-msg');
    const kpiTrend = document.querySelector('#kpi-staff + .kpi-trend');

    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Atualiza o número no menu lateral, o aviso do dashboard e a mensagem "sem pedidos"
    function updateCounters(total) {
        if (badge) {
            badge.innerText = total;
            badge.style.display = total > 0 ? '' : 'none';
        }
        if (kpiTrend) kpiTrend.innerText = `${total} pending approval`;
        table.style.display = total > 0 ? '' : 'none';
        if (emptyMsg) emptyMsg.style.display = total > 0 ? 'none' : 'block';
    }

    function render(staff) {
        tbody.innerHTML = staff.map(s => `
            <tr id="staff-row-${esc(s.staff_id)}">
                <td>${esc(s.name)}<details><summary>Application details</summary>${[['Phone',s.phone],['NIF',s.nif],['Address',s.address],['Department',s.department],['Experience',s.experience],['Notes / Area of interest',s.notes],['Birth date',s.birth_date],['ID number',s.cc_number],['IBAN',s.iban]].filter(([,value])=>value).map(([label,value])=>`<p style="white-space:pre-wrap;overflow-wrap:anywhere"><strong>${esc(label)}:</strong> ${esc(value)}</p>`).join('')}${(s.documents||[]).map(doc=>`<p>${esc(doc.file_name)} (${esc(doc.mime_type)}) <a class="btn-action edit" target="_blank" rel="noopener" href="backend/api/staff_document.php?id=${Number(doc.document_id)}">View</a> <a class="btn-action edit" href="backend/api/staff_document.php?id=${Number(doc.document_id)}&download=1">Download</a></p>`).join('')}</details></td>
                <td>${esc(s.email)}</td>
                <td>${esc(s.nif || '—')}</td>
                <td>${esc(String(s.created_at || '').slice(0, 10))}</td>
                <td><span class="badge-status pending">Pending</span></td>
                <td>
                    <button class="btn-action approve" data-staff-action="approve" data-id="${esc(s.staff_id)}" data-name="${esc(s.name)}"><i class="fa-solid fa-check"></i> Approve</button>
                    <button class="btn-action reject" data-staff-action="reject" data-id="${esc(s.staff_id)}" data-name="${esc(s.name)}"><i class="fa-solid fa-xmark"></i> Reject</button>
                </td>
            </tr>`).join('');
        updateCounters(staff.length);
    }

    let staffLoading=false,staffSignature=null;
    async function loadStaff() {
        if(staffLoading||document.hidden)return;staffLoading=true;
        try {
            const response = await fetch(`${API}?action=pending_staff`,{cache:'no-store'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Could not load the staff requests.');
            const next=JSON.stringify(data.staff);if(next!==staffSignature){render(data.staff);staffSignature=next;}
        } catch (error) {
            tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:20px;color:#b91c1c;">${esc(error.message)}</td></tr>`;
        } finally {staffLoading=false;}
    }

    async function decide(button) {
        const { staffAction, id, name } = button.dataset;
        let reason = '';
        if (staffAction === 'reject') {
            reason = prompt(`Are you sure you want to REJECT the registration of "${name}"?\n\nReason (optional):`);
            if (reason === null) return;
        } else if (!confirm(`Are you sure you want to APPROVE the registration of "${name}"?`)) {
            return;
        }
        button.disabled = true;
        try {
            const response = await fetch(`${API}?action=decide_staff`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: Number(id), decision: staffAction, reason })
            });
            const result = await response.json();
            if (!response.ok || !result.ok) { alert(result.error || 'The operation failed.'); return; }
            alert(staffAction === 'approve'
                ? `Staff member "${name}" was approved successfully!`
                : `The registration of "${name}" was rejected.`);
            if(staffAction==='approve'){
                alert('Initial login password: '+result.default_password+'\nAt the first login the staff member is required to set a new password before using the panel.');
                alert('Access credentials have been sent to '+result.email+'.');
            }
            loadStaff();window.refreshActiveStaff?.();window.refreshAdminDashboard?.();
        } catch (error) {
            alert('Could not reach the server. Check that Apache and MySQL are running in XAMPP.');
        } finally {
            button.disabled = false;
        }
    }

    tbody.addEventListener('click', event => {
        const button = event.target.closest('[data-staff-action]');
        if (button) decide(button);
    });

    loadStaff();setInterval(loadStaff,3000);
})();

// --- O MEU PERFIL: o admin autenticado vê e altera os seus próprios dados (backend/api/profile.php) ---
(function () {
    'use strict';
    const API = 'backend/api/profile.php';
    const form = document.getElementById('my-profile-form');
    if (!form) return;

    const field = name => form.elements.namedItem(name);
    const feedback = document.getElementById('my-profile-feedback');
    const passwordFields = ['current_password', 'new_password', 'confirm_password'];
    const initials = name => name.trim().split(/\s+/).filter(Boolean).filter((_, i, all) => i === 0 || i === all.length - 1).map(part => part[0]).join('').toUpperCase();
    const grid=form.querySelector('.form-grid')||form.querySelector('.profile-grid')||form;
    for(const [name,label] of [['address','Address'],['postal_code','Postal code'],['city','City'],['iban','IBAN']]){
        if(form.elements.namedItem(name))continue;
        const group=document.createElement('div');group.className='form-group';const caption=document.createElement('label'),input=document.createElement('input');input.className='form-control';input.name=name;input.id='my-profile-'+name;caption.htmlFor=input.id;caption.textContent=label;group.append(caption,input);grid.append(group);
    }
    if(form.elements.namedItem('nif')){form.elements.namedItem('nif').readOnly=false;form.elements.namedItem('nif').disabled=false;}
    let profile = null;
    let profileDirty=false;
    form.addEventListener('input',event=>{if(event.target.type!=='file')profileDirty=true;});
    const emailInput=field('email');
    let emailEdited=false,emailDraft='';
    emailInput.readOnly=true;
    emailInput.autocomplete='off';
    const beginEmailEdit=()=>{emailInput.readOnly=false;};
    emailInput.addEventListener('pointerdown',beginEmailEdit);
    emailInput.addEventListener('keydown',event=>{
        if(event.key.length===1||['Backspace','Delete'].includes(event.key))beginEmailEdit();
    });
    emailInput.addEventListener('input',event=>{
        if(!emailInput.readOnly&&event.isTrusted&&event.inputType){emailEdited=true;emailDraft=emailInput.value;}
        else emailInput.value=emailDraft;
    });
    emailInput.addEventListener('change',()=>{emailInput.value=emailDraft;});
    emailInput.addEventListener('blur',()=>{emailInput.readOnly=true;emailInput.value=emailDraft;});




    function setFeedback(message, type) {
        feedback.className = 'profile-feedback' + (type ? ' ' + type : '');
        feedback.textContent = message;
    }

    const photoControls=document.createElement('div');photoControls.className='form-actions';
    const photoFile=document.createElement('input');photoFile.type='file';photoFile.accept='image/jpeg,image/png,image/webp';photoFile.hidden=true;photoFile.id='my-profile-photo';
    const uploadPhoto=document.createElement('button');uploadPhoto.type='button';uploadPhoto.className='btn-secondary-profile';uploadPhoto.textContent='Upload Photo';
    const removePhoto=document.createElement('button');removePhoto.type='button';removePhoto.className='btn-secondary-profile';removePhoto.textContent='Remove Photo';removePhoto.disabled=true;
    const photoHint=document.createElement('small');photoHint.textContent='JPG, PNG or WEBP, up to 5 MB.';
    photoControls.append(photoFile,uploadPhoto,removePhoto,photoHint);feedback.before(photoControls);
    uploadPhoto.addEventListener('click',()=>photoFile.click());
    async function savePhoto(remove=false){
        const file=photoFile.files[0];if(!remove&&!file)return;
        if(file&&!remove&&file.size>5*1024*1024){setFeedback('Choose an image up to 5 MB.','error');photoFile.value='';return;}
        uploadPhoto.disabled=true;removePhoto.disabled=true;setFeedback(remove?'Removing photo...':'Uploading photo...','');
        try{
            const options={method:'POST'};
            if(!remove){const body=new FormData();body.append('photo',file);options.body=body;}
            const response=await fetch(`${API}?action=${remove?'remove_photo':'photo'}`,options),data=await response.json();
            if(!response.ok||!data.ok)throw Error(data.error||'Could not update the profile photo.');
            profile=data.profile;paintIdentity();setFeedback(remove?'Profile photo removed.':'Profile photo saved.','success');
        }catch(error){setFeedback(error.message,'error');}
        finally{photoFile.value='';uploadPhoto.disabled=false;removePhoto.disabled=!profile?.photo_url;}
    }
    photoFile.addEventListener('change',()=>savePhoto());removePhoto.addEventListener('click',()=>savePhoto(true));

    function paintIdentity() {
        document.querySelectorAll('[data-user-name]').forEach(node => { node.textContent = profile.name; });
        document.querySelectorAll('[data-user-role]').forEach(node => { node.textContent = profile.role_label; });
        document.querySelectorAll('[data-user-code]').forEach(node => { node.textContent = profile.code; });
        const photoUrl=profile.photo_url?profile.photo_url+'&v='+Date.now():null;
        document.querySelectorAll('[data-user-initials]').forEach(node=>{
            node.textContent=initials(profile.name);
            if(photoUrl){const image=document.createElement('img');image.src=photoUrl;image.alt=profile.name;image.style.cssText='width:100%;height:100%;object-fit:cover;border-radius:inherit';image.addEventListener('error',()=>{node.textContent=initials(profile.name);});node.replaceChildren(image);}
        });
        document.querySelectorAll('[data-user-photo]').forEach(image=>{image.hidden=!photoUrl;if(photoUrl)image.src=photoUrl;else image.removeAttribute('src');image.alt=profile.name;image.onerror=()=>{image.hidden=true;};});
        removePhoto.disabled=!photoUrl;

    }

    function fillForm() {
        profileDirty=false;
        emailEdited=false;emailDraft=profile.email||'';emailInput.readOnly=true;
        ['name', 'email', 'phone', 'iban', 'nif', 'address', 'postal_code', 'city'].forEach(key => { if (field(key)) field(key).value = profile[key] || ''; });
        if (field('role')) field('role').value = profile.role_label;
        passwordFields.forEach(key => { field(key).value = ''; });
        form.querySelectorAll('.profile-error').forEach(error => { error.textContent = ''; });
        form.querySelectorAll('[aria-invalid]').forEach(input => input.removeAttribute('aria-invalid'));
    }

    function setError(name, message) {
        const input = field(name);
        if (!input) return true;
        const error = document.getElementById(input.id + '-error');
        if (error) error.textContent = message;
        if (message) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid');
        return !message;
    }

    // Validação no browser (o servidor volta a validar tudo)
    function validate() {
        const value = name => field(name) ? field(name).value.trim() : '';
        const checks = {
            name: !value('name') ? 'This field is required.' : !/^[\p{L}\p{M}' .-]{3,100}$/u.test(value('name')) ? 'The name may only contain letters and spaces (minimum 3 characters).' : '',
            email: !value('email') ? 'This field is required.' : !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value('email')) ? 'Enter a valid email address.' : '',
            phone: !value('phone') ? 'This field is required.' : !/^[29]\d{8}$/.test(value('phone')) ? 'Enter a valid Portuguese phone number (9 digits, starting with 2 or 9).' : ''
        };
        if (field('iban')) {
            const iban = value('iban').replace(/\s+/g, '').toUpperCase();
            checks.iban = iban && !/^PT50\d{21}$/.test(iban) ? 'Enter a valid Portuguese IBAN (PT50 followed by 21 digits).' : '';
        }
        const current = field('current_password').value, next = field('new_password').value, confirmation = field('confirm_password').value;
        const changing = Boolean(next || confirmation);
        checks.current_password = changing && !current ? 'Enter your current password.' : '';
        checks.new_password = changing && next.length < 8 ? 'The new password must have at least 8 characters.' : changing && next === current ? 'The new password must be different from the current one.' : '';
        checks.confirm_password = changing && confirmation !== next ? 'The passwords do not match.' : '';
        let firstInvalid = null;
        Object.entries(checks).forEach(([name, message]) => { if (!setError(name, message) && !firstInvalid) firstInvalid = field(name); });
        if (firstInvalid) firstInvalid.focus();
        return !firstInvalid;
    }

    async function load() {
        try {
            const response = await fetch(`${API}?action=me`, { cache: 'no-store' });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error);
            profile = data.profile;
            paintIdentity();
            fillForm();
        } catch (e) {
            setFeedback('Could not load your profile. Check that Apache and MySQL are running in XAMPP.', 'error');
        }
    }

    field('phone').addEventListener('input', () => { field('phone').value = field('phone').value.replace(/\D/g, '').slice(0, 9); });
    form.addEventListener('input', event => { if (event.target.getAttribute('aria-invalid') === 'true') setError(event.target.name, ''); });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        setFeedback('', '');
        if (!profile) return;
        emailInput.value=emailEdited?emailDraft:profile.email;
        if (!validate()) { setFeedback('Please correct the highlighted fields.', 'error'); return; }
        const body = {};
        ['name', 'email', 'phone', 'iban', 'nif', 'address', 'postal_code', 'city', ...passwordFields].forEach(key => { if (field(key)) body[key] = key.endsWith('password') ? field(key).value : field(key).value.trim(); });
        if (!emailEdited) delete body.email;
        if (!field('new_password').value && !field('confirm_password').value) passwordFields.forEach(key=>{delete body[key];});
        const save = form.querySelector('[type="submit"]');
        save.disabled = true;
        try {
            const response = await fetch(`${API}?action=update`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
            const data = await response.json();
            if (!response.ok || !data.ok) { setFeedback(data.error || 'Could not save your profile.', 'error'); return; }
            profile = data.profile;
            paintIdentity();
            fillForm();
            setFeedback(data.password_changed ? 'Your profile and password were updated.' : 'Your profile was updated.', 'success');
        } catch (e) {
            setFeedback('Could not reach the server. Check that Apache and MySQL are running in XAMPP.', 'error');
        } finally {
            save.disabled = false;
        }
    });

    form.addEventListener('reset', event => {
        event.preventDefault();
        if (profile) fillForm();
        setFeedback('', '');
    });

    document.addEventListener('click',event=>{if(!profileDirty&&event.target.closest('a[href="#my-profile"],#menu-my-profile,.sidebar-user-link'))load();});
    window.addEventListener('pageshow',event=>{if(event.persisted&&!profileDirty)load();});
    load();
})();

// Pricing Settings: authenticated administrator, persisted in pricing_settings.
(() => {
    const form=document.getElementById('pricing-settings-form');if(!form)return;
    const fieldset=document.getElementById('pricing-settings-fields'),feedback=document.getElementById('pricing-feedback');
    const keys=['fee_base','rate_km','rate_kg','express_multiplier','platform_commission_percent','priority_offer_timeout_minutes'];
    let version=null,busy=false,dirty=false;
    const field=key=>form.elements.namedItem(key);
    const amount=n=>new Intl.NumberFormat('en-GB',{minimumFractionDigits:2,maximumFractionDigits:2}).format(n);
    function message(text,state=''){feedback.textContent=text;feedback.dataset.state=state;}
    function preview(){
        const values=Object.fromEntries(keys.map(key=>[key,Number(field(key).value)]));
        document.getElementById('pricing-formula').textContent='Base price = €'+amount(values.fee_base)+' + road distance × €'+amount(values.rate_km)+' + chargeable weight × €'+amount(values.rate_kg)+'.';
        document.getElementById('pricing-regimes').textContent='Standard: base price × 1.0. Express: base price × '+values.express_multiplier+' (+'+amount((values.express_multiplier-1)*100)+'%).';
        document.getElementById('pricing-commission-summary').textContent='TrustPort: '+amount(values.platform_commission_percent)+'% of the total. Courier: '+amount(100-values.platform_commission_percent)+'%. Commission is included in the total price.';
    }
    function populate(pricing){
        version=pricing.setting_id;keys.forEach(key=>field(key).value=key==='priority_offer_timeout_minutes'?String(pricing[key]):Number(pricing[key]).toFixed(2));
        dirty=false;preview();
        document.getElementById('pricing-last-saved').textContent='Last saved: '+String(pricing.updated_at).replace('T',' ')+'.';
    }
    async function load(){
        if(busy)return;busy=true;fieldset.disabled=true;message('Loading saved pricing settings…');
        try{const response=await fetch('backend/api/pricing.php',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load pricing settings.');populate(data.pricing);message('Current rates loaded.');}
        catch(error){message(error.message,'error');}
        finally{busy=false;fieldset.disabled=version===null;}
    }
    form.addEventListener('input',()=>{dirty=true;preview();});
    document.getElementById('pricing-reload').addEventListener('click',load);
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(busy||version===null||!form.reportValidity())return;
        const body={setting_id:version,...Object.fromEntries(keys.map(key=>[key,Number(field(key).value)]))};
        busy=true;fieldset.disabled=true;message('Saving pricing settings…');
        try{const response=await fetch('backend/api/pricing.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not save pricing settings.');populate(data.pricing);window.refreshAdminDashboard?.();message('Saved. Order settings and priority acceptance time have been updated.','success');}
        catch(error){message(error.message,'error');}
        finally{busy=false;fieldset.disabled=false;}
    });
    document.querySelector('a[href="#pricing-settings"]').addEventListener('click',()=>{if(!dirty)load();});
    load();
    if(location.hash==='#pricing-settings')switchTab(null,'pricing-settings');
})();

// Active staff uses the same approved SQL accounts as authentication.
(function(){
 let busy=false,signature=null;
 window.refreshActiveStaff=async()=>{
  if(busy||document.hidden)return;busy=true;
  try{
   const response=await fetch('backend/api/auth.php?action=active_staff',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load active staff.');
   const next=JSON.stringify(data.staff);if(next===signature)return;
   employeesData.splice(0,employeesData.length,...data.staff.map(staffEmployee));
   renderEmployeesTable();renderOrganization();filterEmployees();
   const dropdown=document.getElementById('select-employee-dropdown');if(dropdown){const selected=Number(dropdown.value);dropdown.replaceChildren();for(const emp of employeesData){const option=document.createElement('option');option.value=emp.id;option.textContent=emp.empCode+' / '+emp.name;dropdown.append(option);}dropdown.value=String(employeesData.some(emp=>emp.id===currentEditingId)?currentEditingId:employeesData[0]?.id||'');if(signature===null||!employeesData.some(emp=>emp.id===currentEditingId))loadEmployeeData(Number(dropdown.value));}
   signature=next;
  }catch(error){console.error(error);}finally{busy=false;}
 };
 window.refreshActiveStaff();setInterval(window.refreshActiveStaff,3000);
})();

// Importação e exportação CSV (users, vehicles, orders e staff)
(function(){
    const form=document.getElementById('csv-import-form');if(!form)return;
    const entity=document.getElementById('csv-entity'),file=document.getElementById('csv-file'),feedback=document.getElementById('csv-feedback');
    const errors=document.getElementById('csv-errors'),submit=document.getElementById('csv-import-submit'),template=document.getElementById('csv-template'),hint=document.getElementById('csv-columns');
    const hints={
        users:'Required columns: email, name, role (client or courier). Optional: phone, nif, password, address, postal_code, client_type, company_name, company_code, iban. Couriers are created as pending until staff approval. Without a password, the account uses password123.',
        vehicles:'Required columns: license_plate, type_name, brand, model, and a company_code or a courier_email. Optional: color, year, fuel_type, max_weight_kg, max_vol_m3, insurance_expiry_date, inspection_expiry_date, approval_status (approved or pending). Empty capacity uses the vehicle type limits.',
        orders:'Required columns: client_email, pickup_address, dropoff_address, origin_lat, origin_long, dest_lat, dest_long, distance_km, product_description, weight_kg, volume_m3. Optional: service_type, pickup_at, category_id, quantity, notes. Orders are created awaiting payment and priced with the current pricing settings.',
        staff:'Required columns: email, name. Optional: phone, nif, password, birth_date, department, address, iban, monthly_salary, approval_status (approved or pending). Without a password, the account uses password123.'
    };
    function message(text,type=''){feedback.textContent=text;feedback.className='profile-feedback'+(type?' '+type:'');}
    function refresh(){template.href='backend/api/csv.php?action=template&entity='+entity.value;hint.textContent=hints[entity.value];}
    entity.addEventListener('change',()=>{refresh();message('');errors.replaceChildren();});
    refresh();
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(!form.reportValidity())return;
        const chosen=entity.value,body=new FormData();body.append('file',file.files[0]);
        submit.disabled=true;message('Importing…');errors.replaceChildren();
        try{
            const response=await fetch('backend/api/csv.php?action=import&entity='+encodeURIComponent(chosen),{method:'POST',body}),data=await response.json();
            if(!response.ok||!data.ok){
                message(data.error||'Could not import the file.','error');
                for(const text of data.errors||[]){const item=document.createElement('li');item.textContent=text;errors.append(item);}
                return;
            }
            message(data.imported+' row(s) imported successfully.','success');file.value='';
            if(chosen==='staff')window.refreshActiveStaff?.();
            window.refreshAdminDashboard?.();
        }catch{message('Could not reach the server. Check that Apache and MySQL are running in XAMPP.','error');}
        finally{submit.disabled=false;}
    });
    if(location.hash==='#data-transfer')switchTab(null,'data-transfer');
})();
