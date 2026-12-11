// Platform fee as a percentage of the gross amount, taken from the saved amounts.
function feeRate(fee,gross){return gross>0?(Math.round(fee/gross*1000)/10).toLocaleString('en-GB')+'%':'—';}
// Sprint 2: só mostra o painel a quem tem sessão de staff no servidor
document.documentElement.style.visibility = 'hidden';
fetch('backend/api/auth.php?action=me')
  .then(response => response.json())
  .then(data => {
    if (!data.ok || data.user.role !== 'staff') {
      window.location.replace('Login_Staff_HTML.html');
      return;
    }
    document.documentElement.style.visibility = '';
    if (data.user.must_change_password) showMandatoryPasswordChange(data.user);
  })
  .catch(() => window.location.replace('Login_Staff_HTML.html'));

// Primeiro login de um staff aprovado com a password inicial (123456): tem de definir a sua antes de usar o painel.
// A janela não pode ser fechada; o servidor também bloqueia todos os pedidos até a password ser alterada.
function showMandatoryPasswordChange(user) {
  const dialog = document.createElement('dialog');
  dialog.setAttribute('aria-labelledby', 'mandatory-password-title');
  dialog.style.cssText = 'max-width:440px;width:calc(100% - 32px);border:none;border-radius:12px;padding:28px;box-shadow:0 20px 60px rgba(0,0,0,.25);font-family:inherit;';
  dialog.innerHTML = `
    <form novalidate>
      <h2 id="mandatory-password-title" style="margin:0 0 8px;font-size:1.35rem;">Set your new password</h2>
      <p style="margin:0 0 18px;color:#475569;line-height:1.5;">Welcome, <strong></strong>. Your account was approved with the initial password <strong>123456</strong>. For security, you must define your own password before using the staff panel.</p>
      <div class="form-group" style="margin-bottom:12px;"><label for="mandatory-current" style="display:block;font-weight:600;margin-bottom:4px;">Current password *</label><input id="mandatory-current" type="password" autocomplete="current-password" required style="width:100%;padding:10px;box-sizing:border-box;"></div>
      <div class="form-group" style="margin-bottom:12px;"><label for="mandatory-new" style="display:block;font-weight:600;margin-bottom:4px;">New password *</label><input id="mandatory-new" type="password" autocomplete="new-password" required minlength="8" style="width:100%;padding:10px;box-sizing:border-box;"><small style="color:#64748b;">At least 8 characters, one uppercase letter and one number.</small></div>
      <div class="form-group" style="margin-bottom:12px;"><label for="mandatory-confirm" style="display:block;font-weight:600;margin-bottom:4px;">Confirm new password *</label><input id="mandatory-confirm" type="password" autocomplete="new-password" required style="width:100%;padding:10px;box-sizing:border-box;"></div>
      <p class="mandatory-feedback" role="alert" style="color:#b91c1c;min-height:1.2em;margin:4px 0 14px;"></p>
      <div style="display:flex;gap:10px;justify-content:flex-end;">
        <button type="button" class="logout-btn" style="padding:10px 16px;">Log out</button>
        <button type="submit" style="padding:10px 16px;background:#0b2a55;color:#fff;border:none;border-radius:8px;cursor:pointer;">Save password</button>
      </div>
    </form>`;
  dialog.querySelector('p strong').textContent = user.name || user.email || '';
  const form = dialog.querySelector('form'), feedback = dialog.querySelector('.mandatory-feedback');
  const current = dialog.querySelector('#mandatory-current'), next = dialog.querySelector('#mandatory-new'), confirmation = dialog.querySelector('#mandatory-confirm');
  // Não pode ser fechada com Esc
  dialog.addEventListener('cancel', event => event.preventDefault());
  form.addEventListener('submit', async event => {
    event.preventDefault();
    feedback.textContent = '';
    if (!current.value) { feedback.textContent = 'Enter your current password (123456).'; current.focus(); return; }
    if (next.value.length < 8 || !/[A-Z]/.test(next.value) || !/[0-9]/.test(next.value)) { feedback.textContent = 'The new password must have at least 8 characters, one uppercase letter and one number.'; next.focus(); return; }
    if (next.value !== confirmation.value) { feedback.textContent = 'The new passwords do not match.'; confirmation.focus(); return; }
    if (next.value === current.value) { feedback.textContent = 'Choose a password different from the initial one.'; next.focus(); return; }
    const submit = form.querySelector('button[type="submit"]');
    submit.disabled = true;
    try {
      const response = await fetch('backend/api/auth.php?action=change_password', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ current_password: current.value, new_password: next.value, confirm_password: confirmation.value })
      });
      const result = await response.json();
      if (!response.ok || !result.ok) { feedback.textContent = result.error || 'Could not change the password.'; return; }
      alert('Your password was changed. You can now use the staff panel.');
      window.location.reload();
    } catch (error) {
      feedback.textContent = 'Could not reach the server. Check that Apache and MySQL are running in XAMPP.';
    } finally {
      submit.disabled = false;
    }
  });
  document.body.append(dialog);
  dialog.showModal();
  current.focus();
}

// Sprint 2: o logout termina também a sessão no servidor
document.addEventListener('click', async event => {
  const logout = event.target.closest('.logout-btn');
  if (!logout) return;
  event.preventDefault();
  try { await fetch('backend/api/auth.php?action=logout', { method: 'POST' }); } catch {}
  window.location.href = 'menu_administrative.html';
});
// --- 1. SPA NAVIGATION ---
let mapInitialized = false;

function switchMainView(viewId, element) {
    if(viewId==='view-messages')setTimeout(()=>window.internalMessaging?.refresh(),0);
    if(viewId === 'view-payments')window.refreshStaffPayments?.();
    if(viewId === 'view-archive')window.refreshStaffArchive?.();
    document.querySelectorAll('.view-section').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.sidebar .menu-item').forEach(el => el.classList.remove('active'));
    
    document.getElementById(viewId).classList.add('active');
    element.classList.add('active');

    const sosBanner = document.getElementById('global-sos-banner');
    if(viewId === 'view-operations') {
        if(window.staffOperationsBanner)window.staffOperationsBanner();else sosBanner.style.display='none';
        window.refreshStaffOperations?.();
        if(!mapInitialized && typeof L !== 'undefined') {
            setTimeout(() => { initLeafletMap(); mapInitialized = true; }, 100);
        }
    } else {
        sosBanner.style.display = 'none';
    }
}

// --- 2. GLOBAL DRAWER TOGGLE ---
function toggleDetails(id) {
    let row = document.getElementById(id);
    if (row.classList.contains('active')) {
        row.classList.remove('active');
    } else {
        let tbody = row.parentElement;
        let allDetails = tbody.querySelectorAll('.details-row');
        allDetails.forEach(r => r.classList.remove('active'));
        row.classList.add('active');
    }
}

// --- 3. GLOBAL TABLE SEARCH ---
function filterTable(inputId, tbodyId) {
    if(window.filterStaffArchive&&['tbody-orders','tbody-profiles','tbody-fleet-arch'].includes(tbodyId)){window.filterStaffArchive();return;}
    let input = document.getElementById(inputId);
    if(!input) return;
    let filter = input.value.toLowerCase();
    let tbody = document.getElementById(tbodyId);
    if(!tbody) return;
    
    let mainRows = tbody.querySelectorAll('.main-row');

    mainRows.forEach(row => {
        let detailsRow = row.nextElementSibling;
        let fullText = row.textContent.toLowerCase() + (detailsRow ? detailsRow.textContent.toLowerCase() : "");
        
        if (fullText.includes(filter)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
            if (detailsRow) detailsRow.classList.remove('active');
        }
    });
}

// --- 4. ALERTS AND MOCK FUNCTIONS ---
function confirmAction(action, entity) {
    if (confirm("Please confirm you wish to " + action + " " + entity + "?")) { 
        alert("Operation registered in the system. Profile updated."); 
    }
}

function replyTicket(btnElement, rowId) {
    let textarea = btnElement.previousElementSibling;
    if (textarea.value.trim() === "") {
        alert("Error: Please write a reply before sending.");
        return;
    }
    alert("Success! Reply sent to the customer's email and Ticket closed.");
    textarea.value = "";
    toggleDetails(rowId); 
}

function viewDocument(name) { alert("Opening Document: " + name); }
function reallocateOrder(ordId) { alert("Success! Order " + ordId + " has been assigned to the new courier."); }
function exportReport() { alert("Compiling data...\n\nSuccess! The report has been downloaded."); }

// --- 5. TABS LOGIC ---
function switchTab(evt, tabId) {
    let container = evt.currentTarget.closest('.view-section');
    let tabContents = container.querySelectorAll('.tab-content');
    tabContents.forEach(tab => tab.classList.remove('active'));
    
    let tabBtns = container.querySelectorAll('.tabs .tab-btn');
    tabBtns.forEach(btn => btn.classList.remove('active'));
    
    document.getElementById(tabId).classList.add('active');
    evt.currentTarget.classList.add('active');
}

// Fleet Directory Tab Logic
function filterTableFleet(btnElement, filterValue) {
    btnElement.closest('.controls-section').querySelectorAll('.tab-btn-pill').forEach(button=>button.classList.toggle('active',button===btnElement));
    window.staffFleetFilter?.();
}

// Payments & Billing Tab Logic (Live)
function filterTablePayments(btnElement, filterValue) {
    let container = btnElement.closest('.controls-section');
    container.querySelectorAll('.tab-btn-pill').forEach(b => b.classList.remove('active'));
    btnElement.classList.add('active');
    
    let mainRows = document.querySelectorAll('#tbody-pay-live .main-row');
    
    let thEntity = document.getElementById('th-entity-live');
    let thRelated = document.getElementById('th-related-live');
    
    if (filterValue === 'Inbound') {
        thEntity.innerText = 'Client ID';
        thRelated.innerText = 'Order ID';
    } else if (filterValue === 'Outbound') {
        thEntity.innerText = 'Courier ID';
        thRelated.innerText = 'Total Orders';
    } else if (filterValue === 'Profit') {
        thEntity.innerText = 'Entity';
        thRelated.innerText = 'Details';
    }
    
    document.getElementById('search-pay-live').value = '';
    
    mainRows.forEach(row => {
        let type = row.getAttribute('data-type');
        let detailsRow = row.nextElementSibling;
        
        if (type === filterValue) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
            if (detailsRow && detailsRow.classList.contains('active')) {
                detailsRow.classList.remove('active');
            }
        }
    });
    filterTableSearchFin('search-pay-live', 'tbody-pay-live');
}

function filterTableSearchFin(inputId, tbodyId) {
    let input = document.getElementById(inputId);
    let filter = input.value.toLowerCase();
    let tbody = document.getElementById(tbodyId);
    let mainRows = tbody.querySelectorAll('.main-row');

    // Find active tab inside Payments
    let activeTabBtn = document.querySelector('#view-payments .tab-btn-pill.active');
    let currentFilter = activeTabBtn ? activeTabBtn.getAttribute('data-filter') : 'Inbound';

    mainRows.forEach(row => {
        let detailsRow = row.nextElementSibling;
        let fullText = row.textContent.toLowerCase() + (detailsRow ? detailsRow.textContent.toLowerCase() : "");
        let type = row.getAttribute('data-type');
        
        const month = document.getElementById('staff-payment-month')?.value || 'all';
        if (type === currentFilter && fullText.includes(filter) && (month === 'all' || row.dataset.paymentMonth === month)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
            if (detailsRow) detailsRow.classList.remove('active');
        }
    });
    window.staffPaymentEmpty?.();
}

// Archive Payments Tab Logic
function filterTableArchivePayments(btnElement, filterValue) {
    let container = btnElement.closest('.controls-section');
    container.querySelectorAll('.tab-btn-fin').forEach(b => b.classList.remove('active'));
    btnElement.classList.add('active');
    
    let mainRows = document.querySelectorAll('#tbody-payments-archive .main-row');
    
    let thEntity = document.getElementById('th-entity-archive');
    if (filterValue === 'Inbound') {
        thEntity.innerText = 'Client ID';
    } else if (filterValue === 'Outbound') {
        thEntity.innerText = 'Courier ID';
    }
    
    document.getElementById('search-payments-arch').value = '';
    
    mainRows.forEach(row => {
        let type = row.getAttribute('data-type');
        let detailsRow = row.nextElementSibling;
        
        if (type === filterValue) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
            if (detailsRow && detailsRow.classList.contains('active')) {
                detailsRow.classList.remove('active');
            }
        }
    });
    window.filterStaffArchive?.();
}

function filterTableSearchFinArch(inputId, tbodyId) {
    if(window.filterStaffArchive){window.filterStaffArchive();return;}
    let input = document.getElementById(inputId);
    let filter = input.value.toLowerCase();
    let tbody = document.getElementById(tbodyId);
    let mainRows = tbody.querySelectorAll('.main-row');

    let activeTabBtn = document.querySelector('#view-archive .tab-btn-fin.active');
    let currentFilter = activeTabBtn ? activeTabBtn.getAttribute('data-filter') : 'Inbound';

    mainRows.forEach(row => {
        let detailsRow = row.nextElementSibling;
        let fullText = row.textContent.toLowerCase() + (detailsRow ? detailsRow.textContent.toLowerCase() : "");
        let type = row.getAttribute('data-type');
        
        if (type === currentFilter && fullText.includes(filter)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
            if (detailsRow) detailsRow.classList.remove('active');
        }
    });
}

// --- 6. LEAFLET MAP LOGIC ---
let map;
let routeLayer; 
function initLeafletMap() {
    if(!document.getElementById('leaflet-map')) return;
    
    map = L.map('leaflet-map').setView([41.15, -8.61], 12);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '© OpenStreetMap contributors'
    }).addTo(map);
}

function toggleDetailsMap(id, lat1, lon1, lat2, lon2, originName, destName) {
    let row = document.getElementById(id);
    if (row.classList.contains('active')) {
        row.classList.remove('active');
        if (routeLayer) { map.removeLayer(routeLayer); }
        map.setView([41.15, -8.61], 12); 
    } else {
        let tbody = row.parentElement;
        let allDetails = tbody.querySelectorAll('.details-row');
        allDetails.forEach(r => r.classList.remove('active'));
        row.classList.add('active');

        if (routeLayer) { map.removeLayer(routeLayer); } 

        let originMarker = L.marker([lat1, lon1]).bindPopup("<b>Pickup Address:</b> " + originName);
        let destMarker = L.marker([lat2, lon2]).bindPopup("<b>Delivery Address:</b> " + destName);
        routeLayer = L.featureGroup([originMarker, destMarker]).addTo(map);

        let osrmUrl = `https://router.project-osrm.org/route/v1/driving/${lon1},${lat1};${lon2},${lat2}?overview=full&geometries=geojson`;

        fetch(osrmUrl)
        .then(response => response.json())
        .then(data => {
            if(data.routes && data.routes.length > 0) {
                let coords = data.routes[0].geometry.coordinates;
                let latLngs = coords.map(c => [c[1], c[0]]);
                let pathLine = L.polyline(latLngs, {
                    color: id === 'details-ord-sos' ? '#ef4444' : '#3b82f6', 
                    weight: 5
                }).addTo(routeLayer);
                map.fitBounds(routeLayer.getBounds(), {padding: [50, 50]});
            }
        }).catch(err => {
            let pathLine = L.polyline([[lat1, lon1], [lat2, lon2]], {
                color: id === 'details-ord-sos' ? '#ef4444' : '#3b82f6', weight: 5, dashArray: '10, 10' 
            }).addTo(routeLayer);
            map.fitBounds(routeLayer.getBounds(), {padding: [50, 50]});
        });
    }
}
// ==========================================================
// Sprint 2: INBOX (PENDING APPROVALS) LIGADA À BASE DE DADOS
// Substitui as linhas de exemplo da tabela #tbody-admin pelos pedidos reais
// (empresas, estafetas e veículos pendentes) e envia as decisões para o servidor.
// ==========================================================
(() => {
    'use strict';

    const API = 'backend/api/auth.php';
    const tbody = document.getElementById('tbody-admin');
    if (!tbody) return;

    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmtDate = value => {
        if (!value) return '—';
        const d = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(d.getTime()) ? esc(value) : d.toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    };
    const fuelNames = { gasoline: 'Gasoline', diesel: 'Diesel', electric: 'Electric', hybrid: 'Hybrid', gas: 'Gas', none: '—' };

    // Botão para abrir um documento enviado no registo (ou indicação de que não foi enviado)
    function docButton(label, path) {
        return path
            ? `<a class="btn btn-view" href="${esc(path)}" target="_blank" rel="noopener">${esc(label)}</a>`
            : `<span class="btn btn-view" style="opacity:.45;cursor:default;">${esc(label)} (not sent)</span>`;
    }

    // Alerta visual do seguro / inspeção: verde (válido), vermelho (expirado), laranja (sem data)
    const alertStyles = {
        ok: 'background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;',
        expired: 'background:#fef2f2;color:#b91c1c;border:1px solid #fca5a5;font-weight:600;',
        missing: 'background:#fffbeb;color:#b45309;border:1px solid #fde68a;'
    };
    const dateState = value => !value ? 'missing' : (value < new Date().toISOString().slice(0, 10) ? 'expired' : 'ok');
    function alertBadge(label, state, value) {
        const text = state === 'ok' ? `${label} valid until ${value}` : state === 'expired' ? `${label} EXPIRED on ${value}` : `${label} date not provided`;
        return `<span style="display:inline-block;margin:4px 0;padding:3px 8px;border-radius:6px;font-size:12px;${alertStyles[state]}">${esc(text)}</span>`;
    }

    function vehicleBlock(v) {
        return `
        <div class="vehicle-block" data-vehicle-id="${esc(v.vehicle_id)}">
            <strong style="font-size:13px;">${esc(v.brand)} ${esc(v.model)} (${esc(v.year)}) - ${esc(Number(v.max_weight_kg))} kg / ${esc(Number(v.max_vol_m3))} m3</strong>
            <p style="margin:4px 0 8px 0;font-size:12px;color:#475569;">Type: ${esc(v.type_name)} | Fuel: ${esc(fuelNames[v.fuel_type] || v.fuel_type || '—')} | Color: ${esc(v.color || '—')} | Plate: ${esc(v.license_plate)}</p>
            <div style="display:flex;gap:5px;flex-wrap:wrap;margin-bottom:8px;">
                ${v.documents?.length?v.documents.map(doc=>docButton(doc.document_kind+' / '+doc.file_name,'backend/api/vehicle_document.php?id='+Number(doc.document_id))).join(''):docButton('Registration',v.registration_doc)+docButton('Insurance',v.insurance_expiry_doc)+docButton('Inspection',v.inspection_expiry_doc)}
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;font-size:12px;">
                <label>Insurance valid until
                    <input type="date" data-field="insurance" value="${esc(v.insurance_expiry_date || '')}" style="width:100%;">
                    <span data-alert="insurance">${alertBadge('Insurance', v.insurance_status, v.insurance_expiry_date)}</span>
                </label>
                <label>Inspection valid until
                    <input type="date" data-field="inspection" value="${esc(v.inspection_expiry_date || '')}" style="width:100%;">
                    <span data-alert="inspection">${alertBadge('Inspection', v.inspection_status, v.inspection_expiry_date)}</span>
                </label>
            </div>
        </div>`;
    }

    function vehiclesColumn(vehicles, title) {
        const content = vehicles.length ? vehicles.map(vehicleBlock).join('') : '<p style="font-size:12px;color:#64748b;">No vehicles in this request.</p>';
        return `<div class="details-column"><h4>${esc(title)}</h4>
            <p style="font-size:12px;color:#64748b;margin-bottom:10px;">A vehicle is only approved with valid (not expired) insurance and inspection dates. Vehicles without valid dates stay pending.</p>
            ${content}</div>`;
    }

    function rowPair({ type, id, badgeClass, badgeText, applicant, requestId, date, label, details }) {
        const detailsId = `approval-details-${type}-${id}`;
        const button = (action, cls, text) => `<button class="btn ${cls}" style="width:auto;" data-action="${action}" data-type="${type}" data-id="${esc(id)}" data-label="${esc(label)}">${text}</button>`;
        return `
        <tr class="main-row" data-details="${detailsId}">
            <td class="icon-expand">▼</td>
            <td><span class="badge ${badgeClass}">${esc(badgeText)}</span></td>
            <td><strong>${esc(applicant)}</strong></td>
            <td class="request-id">${esc(requestId)}</td>
            <td>${fmtDate(date)}</td>
            <td style="white-space:nowrap;">${button('approve', 'btn-approve', 'Approve')} ${button('reject', 'btn-reject', 'Reject')}</td>
        </tr>
        <tr class="details-row" id="${detailsId}">
            <td colspan="6" style="padding:0;"><div class="details-content">${details}</div></td>
        </tr>`;
    }

    function render(data) {
        let html = '';
        for (const c of data.companies) {
            html += rowPair({
                type: 'company', id: c.company_id, badgeClass: 'type-company', badgeText: 'Fleet Registration (Company)',
                applicant: c.company_name, requestId: c.company_code || `COMP-${c.company_id}`, date: c.created_at,
                label: `the company ${c.company_name} and its fleet`,
                details: `<div class="details-column"><h4>Company Information</h4>
                    <p><strong>NIF:</strong> ${esc(c.nif_company)}</p><p><strong>Email:</strong> ${esc(c.email)}</p>
                    <p><strong>Phone:</strong> ${esc(c.phone || '—')}</p><p><strong>Headquarters:</strong> ${esc(c.address || '—')}</p>
                    <p><strong>Company ID:</strong> ${esc(c.company_code || '—')}</p></div>
                    ${vehiclesColumn(c.vehicles, 'Fleet & Validation Documentation')}`
            });
        }
        for (const c of data.couriers) {
            const affiliate = c.company_id !== null;
            html += rowPair({
                type: 'courier', id: c.courier_id, badgeClass: affiliate ? 'type-affiliate' : 'type-independent',
                badgeText: affiliate ? 'Affiliate Courier (B2B)' : 'Independent Courier',
                applicant: c.name, requestId: `COU-${c.courier_id}`, date: c.created_at, label: `the courier ${c.name}`,
                details: `<div class="details-column"><h4>Courier Information</h4>
                    <p><strong>NIF:</strong> ${esc(c.nif)}</p><p><strong>Email:</strong> ${esc(c.email)}</p>
                    <p><strong>Mobile:</strong> ${esc(c.phone || '—')}</p><p><strong>Address:</strong> ${esc(c.address || '—')}, ${esc(c.postal_code || '')}</p>
                    <p><strong>IBAN:</strong> ${esc(c.iban || '—')}</p>
                    ${affiliate ? `<p style="font-size:12px;color:#047857;font-weight:500;">Works for <strong>${esc(c.company_name)}</strong> (${esc(c.company_code || '')})</p>` : ''}
                    <h4 style="margin-top:15px;">Documents</h4>
                    <div style="display:flex;gap:5px;flex-direction:column;">
                        ${docButton('Profile Photo', c.profile_photo)}${docButton('Citizen Card / ID', c.identity_doc)}
                        ${docButton("Driver's License", c.driving_license_doc)}${docButton('Criminal Record', c.criminal_record_doc)}
                        ${docButton('IBAN Proof', c.iban_proof_doc)}${affiliate ? docButton('Company Affiliation Certificate', c.company_certificate_doc) : ''}
                    </div></div>
                    ${vehiclesColumn(c.vehicles, 'Vehicle(s) & Validation Documentation')}`
            });
        }
        for (const v of data.vehicles) {
            const owner = v.company_name ? `${v.company_name} (company)` : `${v.courier_name || '—'} (courier)`;
            html += rowPair({
                type: 'vehicle', id: v.vehicle_id, badgeClass: 'type-company', badgeText: 'Vehicle Registration',
                applicant: owner, requestId: v.license_plate, date: v.created_at, label: `the vehicle ${v.license_plate}`,
                details: `<div class="details-column"><h4>Owner</h4><p>${esc(owner)}</p>
                    <p style="font-size:12px;color:#64748b;">The owner is already approved; only this vehicle is waiting for approval.</p></div>
                    ${vehiclesColumn([v], 'Vehicle & Validation Documentation')}`
            });
        }
        tbody.innerHTML = html || '<tr><td colspan="6" style="text-align:center;padding:30px;color:#64748b;">No pending requests.</td></tr>';
    }

    let approvalsLoading=false,approvalDecision=false,lastApprovals='';
    async function loadApprovals(force=false) {
        if(approvalsLoading||(approvalDecision&&!force))return;approvalsLoading=true;
        try {
            const response = await fetch(`${API}?action=pending`,{cache:'no-store'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Could not load the pending requests.');
            const snapshot=JSON.stringify(data);
            if(snapshot!==lastApprovals){
                const opened=tbody.querySelector('.details-row.active')?.id;
                const dates=[...tbody.querySelectorAll('[data-vehicle-id] input[type="date"][data-field]')].map(input=>({id:input.closest('[data-vehicle-id]').dataset.vehicleId,field:input.dataset.field,value:input.value}));
                render(data);lastApprovals=snapshot;
                if(opened&&document.getElementById(opened))document.getElementById(opened).classList.add('active');
                for(const date of dates){const input=tbody.querySelector('[data-vehicle-id="'+date.id+'"] input[data-field="'+date.field+'"]');if(input){input.value=date.value;input.dispatchEvent(new Event('input',{bubbles:true}));}}
            }
        } catch (error) {
            if(!lastApprovals)tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:30px;color:#b91c1c;">${esc(error.message)}</td></tr>`;
        } finally {approvalsLoading=false;}
    }

    async function decide(button) {
        const { action, type, id, label } = button.dataset;
        let reason = '';
        if (action === 'reject') {
            reason = prompt(`Reject ${label}?\n\nReason (optional, sent to the applicant):`);
            if (reason === null) return;
        } else if (!confirm(`Approve ${label}?`)) {
            return;
        }
        // Datas de validade escritas pelo staff em cada veículo deste pedido
        const vehicle_dates = {};
        document.getElementById(`approval-details-${type}-${id}`)?.querySelectorAll('[data-vehicle-id]').forEach(block => {
            vehicle_dates[block.dataset.vehicleId] = {
                insurance: block.querySelector('[data-field="insurance"]').value,
                inspection: block.querySelector('[data-field="inspection"]').value
            };
        });
        approvalDecision=true;button.disabled = true;
        try {
            const response = await fetch(`${API}?action=decide`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type, id: Number(id), decision: action, vehicle_dates, reason })
            });
            const result = await response.json();
            if (!response.ok || !result.ok) { alert(result.error || 'The operation failed.'); return; }
            let message = action === 'approve' ? 'Request approved.' : 'Request rejected.';
            if (result.vehicles_approved?.length) message += `\n\nVehicles approved: ${result.vehicles_approved.join(', ')}`;
            if (result.vehicles_still_pending?.length) message += `\n\nVehicles still pending: ${result.vehicles_still_pending.join('; ')}`;
            alert(message);
            await loadApprovals(true);
        } catch (error) {
            alert('Could not reach the server. Check that Apache and MySQL are running in XAMPP.');
        } finally {
            approvalDecision=false;button.disabled = false;
        }
    }

    // Um só listener para a tabela: botões Approve/Reject e abrir/fechar detalhes
    tbody.addEventListener('click', event => {
        const button = event.target.closest('[data-action]');
        if (button) { event.stopPropagation(); decide(button); return; }
        const row = event.target.closest('.main-row');
        if (row && row.dataset.details) toggleDetails(row.dataset.details);
    });

    // Atualiza o alerta enquanto o staff escolhe a data
    tbody.addEventListener('input', event => {
        const input = event.target.closest('input[type="date"][data-field]');
        if (!input) return;
        const field = input.dataset.field;
        input.closest('label').querySelector(`[data-alert="${field}"]`).innerHTML = alertBadge(field === 'insurance' ? 'Insurance' : 'Inspection', dateState(input.value), input.value);
    });

    setInterval(()=>{if(!document.hidden)loadApprovals();},5000);
    window.addEventListener('focus',()=>loadApprovals());
    loadApprovals();
})();

// --- 7. MY PROFILE: o staff autenticado vê e altera os seus próprios dados (backend/api/profile.php) ---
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
    for(const [name,label] of [['address','Address'],['postal_code','Postal code'],['city','City']]){
        if(form.elements.namedItem(name))continue;
        const group=document.createElement('div');group.className='profile-field';const caption=document.createElement('label'),input=document.createElement('input');input.className='form-control';input.name=name;input.id='my-profile-'+name;caption.htmlFor=input.id;caption.textContent=label;group.append(caption,input);grid.append(group);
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

    const photoControls=document.createElement('div');photoControls.className='profile-actions';
    const photoFile=document.createElement('input');photoFile.type='file';photoFile.accept='image/jpeg,image/png,image/webp';photoFile.hidden=true;photoFile.id='my-profile-photo';
    const uploadPhoto=document.createElement('button');uploadPhoto.type='button';uploadPhoto.className='btn btn-view profile-btn';uploadPhoto.textContent='Upload Photo';
    const removePhoto=document.createElement('button');removePhoto.type='button';removePhoto.className='btn btn-view profile-btn';removePhoto.textContent='Remove Photo';removePhoto.disabled=true;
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
            checks.iban = !iban ? 'This field is required.' : !/^PT50\d{21}$/.test(iban) ? 'Enter a valid Portuguese IBAN (PT50 followed by 21 digits).' : '';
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
        if (!field('new_password').value && !field('confirm_password').value) passwordFields.forEach(key => { delete body[key]; });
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
// Live staff fleet directory. Database values are rendered as text, never HTML.
(() => {
    const body=document.getElementById('tbody-fleet-dir');if(!body)return;
    const view=document.getElementById('view-fleet'),feedback=document.getElementById('staff-fleet-feedback');
    const node=(tag,text,cls)=>{const element=document.createElement(tag);if(text!=null)element.textContent=text;if(cls)element.className=cls;return element;};
    let loading=false,signature=null,blocking=false,reloadRequested=false;
    const badge=(text,cls)=>node('span',text,'badge '+cls);
    const statusClass=status=>status==='Available'?'status-ok':status==='Blocked'?'status-sos':status==='In Service'?'status-transit':'status-archived';
    async function blockRecord(kind,id,label,button){
        if(blocking)return;
        const reason=window.prompt('Block '+label+'? Enter the reason for blocking (required):','');if(reason===null)return;
        if(!reason.trim()){window.alert('A blocking reason is required.');return;}
        if(!window.confirm('Confirm blocking '+label+'?'+(kind==='company'?' Its affiliated couriers and active fleet will also be blocked.':'')))return;
        blocking=true;button.disabled=true;
        try{
            const response=await fetch('backend/api/fleet.php?action=block',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({kind,id:Number(id),reason:reason.trim()})}),result=await response.json();
            if(!response.ok||!result.ok)throw Error(result.error||'Could not block this record.');
            signature=null;await load(true);await window.refreshStaffArchive?.();
        }catch(error){window.alert(error.message);}finally{blocking=false;button.disabled=false;}
    }
    // O staff pode mudar o regime (Standard/Express) do estafeta no mês atual
    async function changeWorkMode(entry,mode,button){
        const label=mode==='express'?'Express':'Standard';
        if(!['standard','express'].includes(mode)){window.alert('Choose Standard or Express.');return;}
        if(mode===entry.work_mode){window.alert(entry.name+' is already in '+label+' mode this month.');return;}
        if(!window.confirm('Change the work mode of '+entry.name+' to '+label+' for this month? Any delivery proposal waiting for this courier is cancelled and sent to another courier.'))return;
        button.disabled=true;
        try{
            const response=await fetch('backend/api/fleet.php?action=work_mode',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({courier_id:Number(entry.id),regime_type:mode})}),result=await response.json();
            if(!response.ok||!result.ok)throw Error(result.error||'Could not change the work mode.');
            signature=null;await load(true);
        }catch(error){window.alert(error.message);}finally{button.disabled=false;}
    }
    window.staffFleetFilter=()=>{
        const filter=view.querySelector('.tab-btn-pill.active')?.dataset.filter||'all',query=document.getElementById('search-fleet-dir').value.toLowerCase().trim();
        let visible=0;
        body.querySelectorAll('.main-row').forEach(row=>{
            const details=row.nextElementSibling,match=(filter==='all'||row.dataset.type===filter||row.dataset.status===filter)&&(row.textContent+details.textContent).toLowerCase().includes(query);
            row.hidden=!match;row.style.display=match?'':'none';if(!match)details.classList.remove('active');if(match)visible++;
        });
        const empty=body.querySelector('[data-fleet-empty]');if(empty)empty.hidden=visible>0;
    };
    function render(data){
        const opened=body.querySelector('.details-row.active')?.id,openDocuments=new Set(Array.from(body.querySelectorAll('.staff-fleet-document-list')).filter(element=>!element.hidden).map(element=>element.id)),fragment=document.createDocumentFragment();
        for(const entry of data.rows){
            const row=node('tr',null,'main-row'+(entry.status==='Blocked'?' row-sos':'')),details=node('tr',null,'details-row');
            row.dataset.type=entry.business_model;row.dataset.status=entry.status;details.id='live-fleet-'+entry.key;
            if(details.id===opened)details.classList.add('active');
            const toggle=node('button','▾');toggle.type='button';toggle.setAttribute('aria-label','View '+entry.name);toggle.setAttribute('aria-controls',details.id);toggle.setAttribute('aria-expanded',String(details.id===opened));
            const first=node('td');first.append(toggle);const name=node('td');name.append(node('strong',entry.name),node('span',entry.code,'client-id'));
            const model=node('td');model.append(badge(entry.business_model,entry.business_model==='Fleet Company'?'type-company':entry.business_model==='Affiliate'?'type-affiliate':'type-independent'));
            const count=node('td',entry.vehicles.length+' Vehicle(s) Registered'+(entry.business_model==='Affiliate'?' · Company fleet':''));const status=node('td');status.append(badge(entry.status,statusClass(entry.status)));row.append(first,name,model,count,status);
            row.addEventListener('click',()=>{toggleDetails(details.id);body.querySelectorAll('.main-row button').forEach(button=>button.setAttribute('aria-expanded',String(document.getElementById(button.getAttribute('aria-controls')).classList.contains('active'))));});
            const cell=node('td');cell.colSpan=5;cell.style.padding='0';
            const panel=node('div',null,'details-content staff-fleet-details');
            const company=entry.business_model==='Fleet Company';
            const left=node('div',null,'details-column staff-fleet-column'),right=node('div',null,'details-column staff-fleet-column');
            left.append(node('h4',company?'Company Information':'Courier Information'));
            const fields=[['NIF',entry.nif],['Name',entry.name]];
            if(company)fields.push(['Company manager',entry.manager_name]);
            fields.push(['Email',entry.email],['Phone',entry.phone],['Address',entry.address]);
            if(entry.company_name)fields.push(['Company',entry.company_name]);
            fields.push(['IBAN',entry.iban]);
            for(const [label,value] of fields){const line=node('p');line.append(node('strong',label+': '),document.createTextNode(value==null||value===''?'Not recorded':String(value)));left.append(line);}
            const contactActions=node('div',null,'staff-fleet-actions');
            const message=node(entry.email?'a':'button',company?'Message Company Manager':'Message Courier','btn btn-message');
            if(entry.email){message.href='mailto:'+encodeURIComponent(entry.email)+'?subject='+encodeURIComponent('TrustPort · '+entry.code);}else{message.type='button';message.disabled=true;message.title='No email recorded';}
            const blockProfile=node('button',company?'Block Company':'Block Courier','btn btn-block');blockProfile.type='button';blockProfile.addEventListener('click',()=>blockRecord(company?'company':'courier',entry.id,entry.name,blockProfile));
            if(!company){
                const modeLine=node('div',null,'staff-work-mode'),select=node('select'),change=node('button','Change work mode','btn btn-view');
                select.setAttribute('aria-label','Work mode of '+entry.name+' this month');
                for(const [value,text] of [['','Not chosen yet'],['standard','Standard'],['express','Express']]){const option=node('option',text);option.value=value;option.disabled=value==='';select.append(option);}
                select.value=entry.work_mode||'';change.type='button';
                change.addEventListener('click',()=>changeWorkMode(entry,select.value,change));
                modeLine.append(node('strong','Work mode (this month): '),select,change);left.append(modeLine);
            }
            contactActions.append(message,document.createTextNode(' '),blockProfile);left.append(contactActions);
            right.append(node('h4','Fleet & Validation Documentation'));
            const vehicles=node('div',null,'staff-fleet-vehicles'),documents=node('div',null,'staff-fleet-document-list');
            documents.id=details.id+'-documents';documents.hidden=!openDocuments.has(documents.id);
            documents.append(node('h4','Vehicle Documents'));
            let documentCount=0;
            if(!entry.vehicles.length)vehicles.append(node('p','No active approved vehicles.'));
            for(const vehicle of entry.vehicles){
                const item=node('div',null,'vehicle-row'),info=node('div');
                const title=([vehicle.brand,vehicle.model].filter(Boolean).join(' ')||vehicle.type_name)+(vehicle.year?' ('+vehicle.year+')':'');
                info.append(node('strong',title));
                info.append(node('p',(vehicle.max_weight_kg??'—')+' kg / '+(vehicle.max_vol_m3??'—')+' m³'));
                const plate=node('p');plate.append(node('strong','Plate: '),document.createTextNode(vehicle.license_plate+' · VEH-'+vehicle.vehicle_id));info.append(plate);
                const state=Number(vehicle.blocked)||vehicle.operational_status==='maintenance'?'Blocked':Number(vehicle.in_service)||vehicle.operational_status==='in_use'?'In Service':'Available';
                const stateCell=node('div');stateCell.append(badge(state,statusClass(state)));
                const blockVehicle=node('button','Block Vehicle','btn btn-block');blockVehicle.type='button';blockVehicle.addEventListener('click',()=>blockRecord('vehicle',vehicle.vehicle_id,vehicle.license_plate,blockVehicle));stateCell.append(blockVehicle);item.append(info,stateCell);vehicles.append(item);
                const group=node('div',null,'staff-fleet-document-group');group.append(node('strong',title+' · '+vehicle.license_plate+' · VEH-'+vehicle.vehicle_id));
                let links=0;
                for(const [label,path] of [['Registration',vehicle.registration_doc],['Insurance',vehicle.insurance_expiry_doc],['Inspection',vehicle.inspection_expiry_doc]]){
                    if(typeof path!=='string'||!/^backend\/api\/vehicle_document\.php\?/.test(path))continue;
                    const link=node('a',label+' document');link.href=path;link.target='_blank';link.rel='noopener';group.append(link);links++;documentCount++;
                }
                if(!links)group.append(node('p','No documents recorded.'));
                documents.append(group);
            }
            right.append(vehicles);
            const documentActions=node('div',null,'staff-fleet-actions'),viewDocuments=node('button','View Vehicle Documents','btn btn-view');
            viewDocuments.type='button';viewDocuments.setAttribute('aria-controls',documents.id);viewDocuments.setAttribute('aria-expanded',String(!documents.hidden));
            viewDocuments.addEventListener('click',()=>{documents.hidden=!documents.hidden;viewDocuments.setAttribute('aria-expanded',String(!documents.hidden));});
            viewDocuments.disabled=!entry.vehicles.length;
            if(!documentCount)viewDocuments.title='No documents recorded for these vehicles';
            documentActions.append(viewDocuments);right.append(documentActions);panel.append(left,right,documents);
            cell.append(panel);details.append(cell);fragment.append(row,details);
        }
        const empty=node('tr');empty.dataset.fleetEmpty='';const cell=node('td','No matching approved companies or couriers.');cell.colSpan=5;empty.append(cell);fragment.append(empty);body.replaceChildren(fragment);
        for(const element of view.querySelectorAll('[data-fleet-count]'))element.textContent=data.counts[element.dataset.fleetCount]??0;
        window.staffFleetFilter();
    }
    async function load(force=false){
        if(loading){if(force===true)reloadRequested=true;return;}if(blocking&&force!==true)return;loading=true;
        try{const response=await fetch('backend/api/fleet.php',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load fleet data.');const next=JSON.stringify([data.rows,data.counts]);if(signature!==next){render(data);signature=next;}feedback.textContent='Updated '+new Date().toLocaleTimeString('en-GB')+' · Automatically refreshed every 5 seconds.';}
        catch(error){feedback.textContent=error.message+' Displayed data may be out of date.';}
        finally{loading=false;if(reloadRequested){reloadRequested=false;load(true);}}
    }
    load();setInterval(()=>{if(!document.hidden)load();},5000);
    window.addEventListener('focus',load);document.addEventListener('visibilitychange',()=>{if(!document.hidden)load();});
})();
// Operations tables retain the existing visual structure and read live SQL data.
(() => {
    const awaiting=document.getElementById('tbody-new-orders'),ongoing=document.getElementById('tbody-ongoing');
    if(!awaiting||!ongoing)return;
    const feedback=document.getElementById('staff-operations-feedback');
    const node=(tag,text,cls)=>{const element=document.createElement(tag);if(text!=null)element.textContent=text;if(cls)element.className=cls;return element;};
    const euro=value=>new Intl.NumberFormat('en-GB',{style:'currency',currency:'EUR'}).format(Number(value));
    // SQL stores local Portugal times; format components without changing their timezone.
    const localDate=value=>value?String(value).replace('T',' ').slice(0,16):'Not scheduled';
    // Courier phase is the exact persisted code; lifecycle/payment states are separate.
    const states={paid:'Awaiting Courier',assigned:'Picking Up',in_transit:'In Transit',failed:'Delivery Failed',rto:'Return to Origin'};
    let loading=false,signature=null,sosCount=0,selectedMapKey=null;
    function status(order,allocated){return allocated?(order.courier_phase||order.order_status):(order.courier_id?'Awaiting Vehicle':'Awaiting Courier');}
    function line(column,label,value,coordinates=false){
        const paragraph=node('p');paragraph.append(node('strong',label+': '),document.createTextNode(value==null||value===''?'Not provided':String(value)));
        if(coordinates)paragraph.style.cssText='color:#64748b;font-size:11px;margin-top:-6px;';column.append(paragraph);return paragraph;
    }
    function column(title){const element=node('div',null,'details-column');element.append(node('h4',title));return element;}
    function hasCoordinates(order){return ['origin_lat','origin_long','dest_lat','dest_long'].every(key=>order[key]!==null&&Number.isFinite(Number(order[key])));}
    function mapKey(order){return JSON.stringify([order.order_id,order.origin_lat,order.origin_long,order.dest_lat,order.dest_long,!!order.incident_id]);}
    function clearMap(){if(typeof map!=='undefined'&&map&&routeLayer){map.removeLayer(routeLayer);routeLayer=null;}selectedMapKey=null;}
    function drawMap(order){
        if(!hasCoordinates(order)){clearMap();return;}
        if(!map){if(typeof L==='undefined')return;initLeafletMap();mapInitialized=true;}
        const key=mapKey(order);if(selectedMapKey===key)return;clearMap();selectedMapKey=key;
        const popup=(label,address)=>{const content=node('div');content.append(node('b',label+': '),document.createTextNode(address||'Not provided'));return content;};
        const start=[Number(order.origin_lat),Number(order.origin_long)],end=[Number(order.dest_lat),Number(order.dest_long)];
        const layer=L.featureGroup([L.marker(start).bindPopup(popup('Pickup Address',order.pickup_address)),L.marker(end).bindPopup(popup('Delivery Address',order.dropoff_address))]).addTo(map);routeLayer=layer;
        map.invalidateSize();map.fitBounds(layer.getBounds(),{padding:[50,50]});
        const color=order.incident_id?'#ef4444':'#3b82f6';
        fetch(`https://router.project-osrm.org/route/v1/driving/${start[1]},${start[0]};${end[1]},${end[0]}?overview=full&geometries=geojson`)
            .then(response=>response.json()).then(data=>{if(routeLayer!==layer)return;if(!data.routes?.[0]?.geometry?.coordinates)throw Error('Route unavailable');L.polyline(data.routes[0].geometry.coordinates.map(point=>[point[1],point[0]]),{color,weight:5}).addTo(layer);map.fitBounds(layer.getBounds(),{padding:[50,50]});})
            .catch(()=>{if(routeLayer===layer)L.polyline([start,end],{color,weight:5,dashArray:'10, 10'}).addTo(layer);});
    }
    function rowPair(order,allocated,opened){
        const row=node('tr',null,'main-row'+(order.incident_id?' row-sos':'')),details=node('tr',null,'details-row');details.id='staff-order-details-'+order.order_id;
        if(opened===details.id)details.classList.add('active');
        row.append(node('td','▼','icon-expand'));const id=node('td');id.append(node('strong','#ORD-'+order.order_id));row.append(id);
        if(!allocated){
            const regime=node('td');regime.append(node('span',order.service_type==='express'?'Express':'Standard','badge '+(order.service_type==='express'?'badge-express':'badge-standard')));row.append(regime);
            const client=node('td',order.client_company||order.client_name);client.append(node('span','CLI-'+order.client_id,'client-id'));row.append(client);
        }else{
            const courier=node('td',order.courier_name||'Not assigned');courier.append(node('span','COU-'+order.courier_id,'client-id'));row.append(courier);
            const affiliation=node('td');if(order.company_name){const name=node('strong','('+order.company_name+')');name.style.color='#0369a1';affiliation.append(name);}else affiliation.append(document.createTextNode('(Independent)'));
            affiliation.append(node('span','VEH-'+order.vehicle_id,'client-id'));row.append(affiliation);
        }
        const state=node('td');state.append(node('span',status(order,allocated),'badge '+(order.incident_id?'status-sos':allocated?'status-transit':'status-new')));row.append(state);
        row.addEventListener('click',()=>{toggleDetails(details.id);if(allocated&&details.classList.contains('active'))drawMap(order);else if(allocated)clearMap();});
        const cell=node('td');cell.colSpan=5;cell.style.padding='0';const content=node('div',null,'details-content'+(order.incident_id?' sos-content':''));
        const delivery=column('Delivery Data');line(delivery,'Pickup Address',order.pickup_address);line(delivery,'Pickup Coordinates',order.origin_lat+', '+order.origin_long,true);line(delivery,'Delivery Address',order.dropoff_address);line(delivery,'Delivery Coordinates',order.dest_lat+', '+order.dest_long,true);
        line(delivery,'Route ID',order.route_id?'RT-'+order.route_id:'Not assigned');line(delivery,'Scheduled Pickup',localDate(order.pickup_at));line(delivery,'Target Date',localDate(order.expected_delivery_time));
        if(allocated)line(delivery,'Client',(order.client_company||order.client_name)+' - CLI-'+order.client_id);
        const cargo=column(allocated?'Cargo & Vehicle':'Cargo Specifications'),products=order.products||[];
        line(cargo,'Category',[...new Set(products.map(product=>product.category))].join(', '));line(cargo,'Description',products.map(product=>product.quantity+'x / '+product.description+' / '+product.weight_kg+' kg / '+product.volume_m3+' m³').join('; '));
        line(cargo,'Delivery Instructions',order.notes);
        if(allocated)line(cargo,'Vehicle',[order.vehicle_type,order.vehicle_name,order.license_plate?'('+order.license_plate+')':''].filter(Boolean).join(' '));else line(cargo,'Client',(order.client_company||order.client_name)+' - CLI-'+order.client_id);
        line(cargo,'Price',euro(order.price));content.append(delivery,cargo);
        if(allocated){
            const actions=column(order.incident_id?'Emergency Reallocation':'Operational Actions');actions.style.cssText=order.incident_id?'background-color:#fef2f2;padding:15px;border-radius:8px;border:1px solid #fca5a5;':'display:flex;flex-direction:column;';
            if(order.incident_id){line(actions,'Incident',order.incident_type);line(actions,'Courier assessment',({can_complete:'Can complete the order',can_complete_delayed:'Can complete with a delay',cannot_complete:'Cannot complete the order'})[order.delivery_outlook]||'Not provided');line(actions,'Location',order.incident_address||order.incident_lat+', '+order.incident_long);const description=node('p',order.incident_description);description.style.cssText='color:#b91c1c;font-weight:bold;font-size:13px;margin-bottom:12px;';actions.append(description);
                const button=node('button','Return to Pending','btn btn-assign');button.type='button';button.style.backgroundColor='#ef4444';actions.append(button);
                const keep=node('button','Continue with Current Courier','btn btn-assign');keep.type='button';keep.style.marginTop='10px';actions.append(keep);
                const result=node('p');result.setAttribute('role','status');actions.append(result);
                async function resolveIncident(requeue){
                    if(!confirm(requeue?'Return this order to pending acceptance? The current assignment will end and another courier can accept it.':'Allow the current courier to continue this order despite the incident?'))return;
                    button.disabled=true;keep.disabled=true;result.textContent='Updating...';
                    try{
                        const response=await fetch('backend/api/orders.php?action='+(requeue?'requeue_sos':'continue_sos'),{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({order_id:Number(order.order_id),incident_id:Number(order.incident_id)})}),data=await response.json();
                        if(!response.ok||!data.ok)throw Error(data.error||'Could not save the SOS decision.');
                        result.textContent=requeue?'Order returned to pending acceptance.':'The current courier can continue the order.';window.refreshStaffOperations();
                    }catch(error){result.textContent=error.message;button.disabled=false;keep.disabled=false;}
                }
                button.addEventListener('click',()=>resolveIncident(true));
                keep.addEventListener('click',()=>resolveIncident(false));
            }
            const bottom=node('div');bottom.style.marginTop='auto';const guide=node('button','View Transport Guide','btn btn-view');guide.type='button';guide.style.marginBottom='0';guide.addEventListener('click',()=>window.open('backend/api/transport_guide.php?order_id='+encodeURIComponent(order.order_id),'_blank','noopener,noreferrer'));bottom.append(guide);actions.append(bottom);
            const resolved=(order.sos_history||[]).filter(incident=>incident.status==='resolved');
            if(resolved.length){
                const history=node('details'),heading=node('summary','SOS history');history.append(heading);
                for(const incident of resolved){
                    const entry=node('div');line(entry,'SOS',incident.incident_id);line(entry,'Reported',localDate(incident.reported_at));line(entry,'Courier assessment',({can_complete:'Can complete',can_complete_delayed:'Can complete with a delay',cannot_complete:'Cannot complete'})[incident.delivery_outlook]||'Not provided');line(entry,'Location',incident.incident_address);line(entry,'Description',incident.incident_description);line(entry,'Decision',incident.resolution_action==='continue_delivery'?'Continue with current courier':incident.resolution_action==='return_to_pending'?'Return to pending':'Not recorded');line(entry,'Staff',incident.staff_name);line(entry,'Resolved',localDate(incident.resolved_at));history.append(entry);
                }
                actions.append(history);
            }
            content.append(actions);
        }
        cell.append(content);details.append(cell);return [row,details];
    }
    function renderTable(body,orders,allocated){
        const opened=body.querySelector('.details-row.active')?.id,fragment=document.createDocumentFragment();
        for(const order of orders)fragment.append(...rowPair(order,allocated,opened));
        if(!orders.length){const row=node('tr'),cell=node('td',allocated?'No ongoing orders.':'No paid orders awaiting allocation.');cell.colSpan=5;row.append(cell);fragment.append(row);}
        body.replaceChildren(fragment);filterTable(allocated?'search-ongoing':'search-new-orders',body.id);
    }
    window.staffOperationsBanner=()=>{
        const banner=document.getElementById('global-sos-banner');banner.style.display=document.getElementById('view-operations').classList.contains('active')&&sosCount?'block':'none';
        banner.replaceChildren(node('strong','SYSTEM ALERT: '),document.createTextNode('There '+(sosCount===1?'is 1 order':'are '+sosCount+' orders')+' in SOS state awaiting Staff intervention. '));
        const link=node('a','View on Tracking Map');link.href='#';link.style.cssText='color:white;text-decoration:underline;';link.addEventListener('click',event=>{event.preventDefault();document.getElementById('search-ongoing').focus();});banner.append(link,document.createTextNode('.'));
    };
    window.refreshStaffOperations=async()=>{
        if(loading)return;loading=true;
        try{const response=await fetch('backend/api/orders.php?action=staff_operations',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load operations.');const next=JSON.stringify([data.awaiting,data.ongoing]);
            if(next!==signature){renderTable(awaiting,data.awaiting,false);renderTable(ongoing,data.ongoing,true);signature=next;const selected=data.ongoing.find(order=>document.getElementById('staff-order-details-'+order.order_id)?.classList.contains('active'));if(selected)drawMap(selected);else clearMap();}
            sosCount=data.ongoing.filter(order=>order.incident_id).length;window.staffOperationsBanner();feedback.hidden=true;
        }catch(error){feedback.textContent=error.message+' Displayed orders may be out of date.';feedback.hidden=false;}
        finally{loading=false;}
    };
    window.refreshStaffOperations();setInterval(()=>{if(!document.hidden)window.refreshStaffOperations();},3000);
    window.addEventListener('focus',window.refreshStaffOperations);document.addEventListener('visibilitychange',()=>{if(!document.hidden)window.refreshStaffOperations();});
})();
// Approved client payments, with the original inbound table and breakdown layout.
(() => {
    const body=document.getElementById('tbody-pay-live'),month=document.getElementById('staff-payment-month');
    if(!body||!month)return;
    const feedback=document.getElementById('staff-payments-feedback');
    const node=(tag,text,cls)=>{const element=document.createElement(tag);if(text!=null)element.textContent=text;if(cls)element.className=cls;return element;};
    const money=value=>value===null?'Not recorded':'€ '+Number(value).toFixed(2);
    const period=payment=>payment.paid_at?String(payment.paid_at).slice(0,7):'unknown';
    const regime=payment=>({standard:'Standard',express:'Express',same_day:'Same Day'}[payment.service_type]||payment.service_type);
    const method=payment=>({card:'Card',mbway:'MB WAY',paypal:'PayPal',multibanco:'Multibanco'}[payment.payment_method]||payment.payment_method);
    let payments=[],payouts=[],ledgers=[],loading=false,signature=null;
    function detail(column,label,value,inline=false){const line=node('p');line.append(node('strong',label+': '),inline?node('span',value??'Not recorded','inline-id'):document.createTextNode(value??'Not recorded'));column.append(line);}
    function column(title,style){const element=node('div',null,'details-column');element.style.cssText=style;element.append(node('h4',title));return element;}
    function financial(column,label,value,total=false){const row=node('div',null,total?'financial-total':'financial-row');row.append(node('span',label),node('span',money(value)));column.append(row);}
    function receipt(payment){
        const text=['TrustPort — Payment Receipt','Transaction: TXN-IN-'+payment.payment_id,'Reference: '+(payment.transaction_reference||'Not recorded'),'Order: ORD-'+payment.order_id,'Type: '+(payment.payment_type==='rto'?'RTO fee (reweigh at pickup)':'Order payment'),'Client: '+(payment.client_company||payment.client_name),'Client ID: CLI-'+payment.client_id,'Date Processed: '+(payment.paid_at||'Not recorded'),'Method: '+method(payment),'Payment details: '+(payment.transaction_details||'Not recorded'),'Regime: '+regime(payment),'Courier allocation: '+money(payment.courier_amount),'TrustPort commission: '+money(payment.comission_amount),'Total Paid by Client: '+money(payment.amount),'Status: Paid'].join('\n');
        const url=URL.createObjectURL(new Blob([text],{type:'text/plain;charset=utf-8'})),link=node('a');link.href=url;link.download='TrustPort-payment-'+payment.payment_id+'.txt';link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }
    function paymentRows(payment,opened){
        const row=node('tr',null,'main-row'),details=node('tr',null,'details-row');row.dataset.type='Inbound';row.dataset.paymentMonth=period(payment);row.dataset.liveInvoice='';details.dataset.liveInvoice='';details.id='live-payment-'+payment.payment_id;if(details.id===opened)details.classList.add('active');
        row.append(node('td','▼','icon-expand'));const transaction=node('td');transaction.append(node('strong','#TXN-IN-'+payment.payment_id));row.append(transaction);
        const client=node('td',payment.client_company||payment.client_name);client.append(node('span','CLI-'+payment.client_id,'client-id'));row.append(client);
        const order=node('td');order.append(node('span','#ORD-'+payment.order_id,'client-id'));row.append(order);
        const amount=node('td');const badge=node('span',payment.payment_type==='rto'?'RTO fee':'Inbound','badge type-inbound');badge.style.marginTop='4px';amount.append(node('strong',money(payment.amount)),node('br'),badge);row.append(amount);
        const status=node('td');status.append(node('span','Paid','badge status-paid'));row.append(status);row.addEventListener('click',()=>toggleDetails(details.id));
        const cell=node('td');cell.colSpan=6;cell.style.padding='0';const content=node('div',null,'details-content');
        const transactionDetails=column('Transaction Details','flex:1.2;');detail(transactionDetails,'Date Processed',payment.paid_at);detail(transactionDetails,'Method',method(payment));detail(transactionDetails,'Client ID','CLI-'+payment.client_id,true);detail(transactionDetails,'Regime',regime(payment));detail(transactionDetails,'Reference',payment.transaction_reference);if(payment.transaction_details)detail(transactionDetails,'Payment details',payment.transaction_details);
        const breakdown=column('Financial Breakdown','flex:1.5;background-color:#f8fafc;padding:15px;border-radius:8px;border:1px solid #e2e8f0;');
        if(payment.payment_type==='rto')detail(transactionDetails,'RTO reason',payment.rto_reason||'Weight above the declared value');financial(breakdown,payment.courier_amount===null?(payment.payment_type==='rto'?'RTO fee':'Delivery Rate ('+regime(payment)+')'):'Courier allocation ('+(payment.payment_type==='rto'?'RTO fee':regime(payment))+')',payment.courier_amount===null?payment.amount:payment.courier_amount);financial(breakdown,'TrustPort commission',payment.comission_amount);financial(breakdown,'Total Paid by Client',payment.amount,true);
        const actions=column('','flex:1;display:flex;flex-direction:column;justify-content:flex-end;');actions.replaceChildren();const download=node('button','Download Receipt','btn btn-view');download.type='button';download.addEventListener('click',()=>receipt(payment));actions.append(download);content.append(transactionDetails,breakdown,actions);cell.append(content);details.append(cell);return [row,details];
    }
    const cents=value=>money(value/100);
    const monthName=value=>new Intl.DateTimeFormat('en-GB',{month:'long',year:'numeric',timeZone:'Europe/Lisbon'}).format(new Date(value+'-15T12:00:00Z'));
    function exportRows(filename,rows){
        const quote=value=>'"'+String(value??'').replace(/^[=+@-]/,"'$&").replace(/"/g,'""')+'"';
        const url=URL.createObjectURL(new Blob(['\uFEFF'+rows.map(row=>row.map(quote).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'})),link=node('a');link.href=url;link.download=filename;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }
    function payoutRows(payout,opened){
        const row=node('tr',null,'main-row'),details=node('tr',null,'details-row');row.dataset.type='Outbound';row.dataset.paymentMonth=payout.period;row.dataset.liveSettlement='';details.dataset.liveSettlement='';details.id='live-payout-'+payout.key;if(details.id===opened)details.classList.add('active');
        row.append(node('td','▼','icon-expand'));const id=node('td');id.append(node('strong','#TXN-OUT-'+payout.key));row.append(id);
        const courier=node('td',payout.courier_name);courier.append(node('span','COU-'+payout.courier_id,'client-id'));row.append(courier,node('td',payout.orders.length+' Order'+(payout.orders.length===1?'':'s')));
        const amount=node('td'),badge=node('span','Outbound','badge type-outbound');badge.style.marginTop='4px';amount.append(node('strong',cents(payout.net_cents)),node('br'),badge);row.append(amount);const status=node('td');status.append(node('span',payout.status,'badge status-pending'));row.append(status);row.addEventListener('click',()=>toggleDetails(details.id));
        const cell=node('td');cell.colSpan=6;cell.style.padding='0';const content=node('div',null,'details-content');
        const info=column('Payout Details','flex:1.2;');detail(info,'Method','SEPA Transfer');detail(info,'Courier ID','COU-'+payout.courier_id,true);detail(info,'Period',monthName(payout.period));detail(info,'Related Orders',payout.orders.map(order=>'#ORD-'+order.order_id).join(', '),true);
        const breakdown=column('Financial Breakdown','flex:1.5;background-color:#f8fafc;padding:15px;border-radius:8px;border:1px solid #e2e8f0;');financial(breakdown,'Deliveries Earned ('+payout.orders.length+')',payout.gross_cents/100);const fee=node('div',null,'financial-row');fee.style.color='#ef4444';fee.append(node('span','Platform Fee ('+feeRate(payout.fee_cents,payout.gross_cents)+')'),node('span','- '+cents(payout.fee_cents)));breakdown.append(fee);financial(breakdown,'Total to Transfer',payout.net_cents/100,true);
        const actions=column('','flex:1;display:flex;flex-direction:column;justify-content:flex-end;');actions.replaceChildren();const process=node('button','Process Payment','btn btn-action');process.type='button';process.addEventListener('click',async()=>{
            process.disabled=true;feedback.hidden=false;feedback.textContent='Recording payout…';
            try{const response=await fetch('backend/api/orders.php?action=process_payout',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({courier_id:payout.courier_id,period:payout.period,expected_net_cents:payout.net_cents,order_ids:payout.orders.map(order=>order.order_id)})}),result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Could not process payout.');signature=null;await window.refreshStaffPayments();await window.refreshStaffArchive?.();}
            catch(error){feedback.textContent=error.message;feedback.hidden=false;}
            finally{process.disabled=false;}
        });
        const statement=node('button','View Statement','btn btn-view');statement.type='button';statement.addEventListener('click',()=>exportRows('TrustPort-payout-'+payout.key+'.csv',[['Courier ID','Courier','Period','Order','e-POD Submitted','Gross EUR','Platform Fee EUR','Fee %','Net EUR'],...payout.orders.map(order=>['COU-'+payout.courier_id,payout.courier_name,payout.period,'ORD-'+order.order_id,order.submitted_at,(order.gross_cents/100).toFixed(2),(order.fee_cents/100).toFixed(2),feeRate(order.fee_cents,order.gross_cents),(order.net_cents/100).toFixed(2)])]));actions.append(process,statement);content.append(info,breakdown,actions);cell.append(content);details.append(cell);return [row,details];
    }
    function ledgerRows(ledger,opened){
        const row=node('tr',null,'main-row'),details=node('tr',null,'details-row');row.dataset.type='Profit';row.dataset.paymentMonth=ledger.period;row.dataset.liveSettlement='';details.dataset.liveSettlement='';details.id='live-ledger-'+ledger.period;if(details.id===opened)details.classList.add('active');
        row.append(node('td','▼','icon-expand'));const id=node('td');id.append(node('strong','#FEE-'+ledger.period+'-ALL'));row.append(id,node('td','TrustPort'));const orders=node('td');orders.append(node('span',ledger.order_count+' Completed Orders','client-id'));row.append(orders);
        const amount=node('td'),badge=node('span','Platform Revenue','badge status-profit');badge.style.marginTop='4px';amount.append(node('strong',cents(ledger.fee_cents)),node('br'),badge);row.append(amount);const status=node('td');status.append(node('span','Accrued','badge status-paid'));row.append(status);row.addEventListener('click',()=>toggleDetails(details.id));
        const cell=node('td');cell.colSpan=6;cell.style.padding='0';const content=node('div',null,'details-content profit-content'),info=column('Ledger Details','flex:1.2;');detail(info,'Aggregation Period',monthName(ledger.period)+' (Live)');detail(info,'Source','Platform commission on '+ledger.order_count+' Completed Orders with e-POD');
        const breakdown=column('Profit Breakdown','flex:1.5;background-color:#f8fafc;padding:15px;border-radius:8px;border:1px solid #e2e8f0;');for(const courier of ledger.couriers)financial(breakdown,'Fee from '+courier.courier_name,courier.fee_cents/100);const total=node('div',null,'financial-profit');total.append(node('span','Net Platform Revenue'),node('span',cents(ledger.fee_cents)));breakdown.append(total);
        const actions=column('','flex:1;display:flex;flex-direction:column;justify-content:flex-end;');actions.replaceChildren();const csv=node('button','Export CSV','btn btn-view');csv.type='button';csv.addEventListener('click',()=>exportRows('TrustPort-fees-'+ledger.period+'.csv',[['Period','Courier ID','Courier','Platform Fee EUR'],...ledger.couriers.map(courier=>[ledger.period,'COU-'+courier.courier_id,courier.courier_name,(courier.fee_cents/100).toFixed(2)])]));actions.append(csv);content.append(info,breakdown,actions);cell.append(content);details.append(cell);return [row,details];
    }
    function renderSettlements(){
        const opened=body.querySelector('[data-live-settlement].active')?.id,fragment=document.createDocumentFragment();body.querySelectorAll('[data-live-settlement]').forEach(element=>element.remove());
        for(const payout of payouts)fragment.append(...payoutRows(payout,opened));for(const ledger of ledgers)fragment.append(...ledgerRows(ledger,opened));body.append(fragment);
    }
    window.staffPaymentEmpty=()=>{
        const active=document.querySelector('#view-payments .tab-btn-pill.active')?.dataset.filter;
        for(const type of ['Inbound','Outbound','Profit']){const empty=body.querySelector(type==='Inbound'?'[data-live-invoice-empty]':'[data-live-settlement-empty="'+type+'"]');if(empty)empty.hidden=active!==type||[...body.querySelectorAll('.main-row[data-type="'+type+'"]')].some(row=>row.style.display!=='none');}
    };
    function metrics(){
        const selected=payments.filter(payment=>month.value==='all'||period(payment)===month.value);
        const revenue=selected.reduce((sum,payment)=>sum+Math.round(Number(payment.amount)*100),0)/100;
        const value=document.getElementById('staff-payment-revenue'),parts=revenue.toFixed(2).split('.'),decimals=node('span','.'+parts[1]);decimals.style.fontSize='16px';value.replaceChildren(document.createTextNode('€ '+parts[0]),decimals);
        const selectedPayouts=payouts.filter(payout=>month.value==='all'||payout.period===month.value);
        for(const [id,key] of [['staff-payment-payouts','net_cents'],['staff-payment-fees','fee_cents']]){const source=id==='staff-payment-fees'?ledgers.filter(ledger=>month.value==='all'||ledger.period===month.value):selectedPayouts;const value=document.getElementById(id),parts=(source.reduce((sum,item)=>sum+item[key],0)/100).toFixed(2).split('.'),decimals=node('span','.'+parts[1]);decimals.style.fontSize='16px';value.replaceChildren(document.createTextNode('€ '+parts[0]),decimals);}
        const count=document.getElementById('staff-payment-order-count');count.replaceChildren(document.createTextNode(ledgers.filter(ledger=>month.value==='all'||ledger.period===month.value).reduce((sum,ledger)=>sum+ledger.order_count,0)+' '),node('span',month.value==='all'?'All Months':'Selected Month','kpi-subtitle'));
    }
    function months(){
        const selected=month.value||'all',periods=new Set([...payments.map(period),...payouts.map(payout=>payout.period)]);if(selected!=='all')periods.add(selected);const fragment=document.createDocumentFragment(),all=node('option','All months');all.value='all';fragment.append(all);
        for(const value of [...periods].sort().reverse()){const label=value==='unknown'?'Date not recorded':new Intl.DateTimeFormat('en-GB',{month:'long',year:'numeric',timeZone:'Europe/Lisbon'}).format(new Date(value+'-15T12:00:00Z'));const option=node('option',label);option.value=value;fragment.append(option);}month.replaceChildren(fragment);month.value=selected;
    }
    function render(){
        const opened=body.querySelector('[data-live-invoice].active')?.id,fragment=document.createDocumentFragment();
        body.querySelectorAll('[data-live-invoice],[data-live-invoice-empty]').forEach(element=>element.remove());
        for(const payment of payments)fragment.append(...paymentRows(payment,opened));const empty=node('tr');empty.dataset.liveInvoiceEmpty='';const cell=node('td','No approved client payments match this period or search.');cell.colSpan=6;empty.append(cell);fragment.append(empty);body.insertBefore(fragment,body.firstChild);
        renderSettlements();months();metrics();filterTableSearchFin('search-pay-live','tbody-pay-live');
    }
    window.refreshStaffPayments=async()=>{
        if(loading)return;loading=true;
        try{const response=await fetch('backend/api/orders.php?action=staff_payments',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load payments.');const next=JSON.stringify([data.payments,data.payouts,data.ledgers]);if(next!==signature){payments=data.payments;payouts=data.payouts;ledgers=data.ledgers;signature=next;render();}feedback.hidden=true;}
        catch(error){feedback.textContent=error.message+' Displayed payments may be out of date.';feedback.hidden=false;}
        finally{loading=false;}
    };
    month.addEventListener('change',()=>{metrics();filterTableSearchFin('search-pay-live','tbody-pay-live');});
    window.refreshStaffPayments();setInterval(()=>{if(!document.hidden)window.refreshStaffPayments();},3000);window.addEventListener('focus',window.refreshStaffPayments);document.addEventListener('visibilitychange',()=>{if(!document.hidden)window.refreshStaffPayments();});
})();
// Archive & Audit: all four tabs read server records; no illustrative rows.
(() => {
    const view=document.getElementById('view-archive');if(!view)return;
    const feedback=document.getElementById('staff-archive-feedback');
    const node=(tag,text,cls)=>{const element=document.createElement(tag);if(text!=null)element.textContent=text;if(cls)element.className=cls;return element;};
    const money=value=>'€ '+Number(value).toFixed(2),stamp=value=>value||'Not recorded';
    let loading=false,signature=null;
    const badge=(text,cls)=>node('span',text,'badge '+cls);
    function identity(name,code){const cell=node('td',name||'Not recorded');if(code)cell.append(node('span',code,'client-id'));return cell;}
    function strong(text){const cell=node('td');cell.append(node('strong',text));return cell;}
    function status(text,cls){const cell=node('td');cell.append(badge(text,cls));return cell;}
    function column(title,values){const col=node('div',null,'details-column');col.append(node('h4',title));for(const [label,value] of values){const line=node('p');line.append(node('strong',label+': '),document.createTextNode(stamp(value)));col.append(line);}return col;}
    function pair(key,date,cells,columns,type){
        const row=node('tr',null,'main-row'),details=node('tr',null,'details-row');row.dataset.archiveDate=date?String(date).slice(0,10):'';if(type)row.dataset.type=type;
        details.id='archive-'+key;row.append(node('td','▼','icon-expand'),...cells);row.addEventListener('click',()=>toggleDetails(details.id));
        const cell=node('td');cell.colSpan=cells.length+1;cell.style.padding='0';const content=node('div',null,'details-content');content.append(...columns);cell.append(content);details.append(cell);return [row,details];
    }
    function download(filename,rows){const quote=value=>'"'+String(value??'').replace(/^[=+@-]/,"'$&").replace(/"/g,'""')+'"';const url=URL.createObjectURL(new Blob(['\uFEFF'+rows.map(row=>row.map(quote).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'})),link=node('a');link.href=url;link.download=filename;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);}
    function fill(id,records,count){const body=document.getElementById(id),opened=body.querySelector('.details-row.active')?.id,fragment=document.createDocumentFragment();for(const rows of records){if(rows[1].id===opened)rows[1].classList.add('active');fragment.append(...rows);}const empty=node('tr');empty.dataset.archiveEmpty='';const cell=node('td','No matching archived records.');cell.colSpan=count;empty.append(cell);fragment.append(empty);body.replaceChildren(fragment);}
    window.filterStaffArchive=()=>{
        const start=document.getElementById('archive-date-start').value,end=document.getElementById('archive-date-end').value;
        for(const [id,search] of [['tbody-orders','search-orders'],['tbody-profiles','search-profiles'],['tbody-fleet-arch','search-fleet-arch'],['tbody-payments-archive','search-payments-arch']]){
            const body=document.getElementById(id),query=document.getElementById(search).value.toLowerCase(),type=view.querySelector('.tab-btn-fin.active')?.dataset.filter||'Inbound';let visible=0;
            body.querySelectorAll('.main-row').forEach(row=>{const details=row.nextElementSibling,date=row.dataset.archiveDate,match=(!start||(date&&date>=start))&&(!end||(date&&date<=end))&&(row.textContent+details.textContent).toLowerCase().includes(query)&&(id!=='tbody-payments-archive'||row.dataset.type===type);row.style.display=match?'':'none';if(!match)details.classList.remove('active');else visible++;});
            const empty=body.querySelector('[data-archive-empty]');if(empty)empty.hidden=visible>0;
        }
    };
    function render(data){
        fill('tbody-orders',data.completed.map(order=>{
            const audit=column('Audit & Billing',[['e-POD Submitted',order.archive_date]]);
            const guide=node('a','View Transport Guide','btn btn-view');guide.href='backend/api/transport_guide.php?order_id='+encodeURIComponent(order.order_id);guide.target='_blank';guide.rel='noopener noreferrer';audit.append(guide);
            for(const [kind,exists] of [['photo',order.has_photo],['signature',order.has_signature]])if(Number(exists)){const link=node('a',kind==='photo'?'e-POD (Delivery Photo)':'e-POD (Digital Signature)','btn btn-view');link.href='backend/api/orders.php?action=pod_image&order_id='+order.order_id+'&kind='+kind;link.target='_blank';link.rel='noopener';audit.append(link);}
            if(!Number(order.has_photo)&&!Number(order.has_signature))audit.append(node('p','Legacy e-POD record stored; original image unavailable.'));
            return pair('order-'+order.order_id,order.archive_date,[strong('#ORD-'+order.order_id),node('td',stamp(order.archive_date)),identity(order.courier_name,order.courier_id?'COU-'+order.courier_id:null),node('td',money(order.price)),status('Delivered','status-ok')],[column('Delivery Data',[['Pickup Address',order.pickup_address],['Delivery Address',order.dropoff_address],['Route ID',order.route_id?'RT-'+order.route_id:null],['Client',order.client_name+' · CLI-'+order.client_id]]),column('Execution',[['Vehicle Used',[order.vehicle_name,order.license_plate].filter(Boolean).join(' · ')],['Vehicle ID',order.vehicle_id?'VEH-'+order.vehicle_id:null],['Regime Type',order.service_type==='express'?'Express':'Standard'],['Delivery Instructions',order.notes]]),audit]);
        }),6);
        fill('tbody-profiles',data.profiles.map(profile=>pair('profile-'+profile.archive_key,profile.archive_date,[identity(profile.name,profile.code),node('td',stamp(profile.nif)),node('td',stamp(profile.archive_date)),status(profile.status,profile.status==='Blocked'?'status-sos':profile.status==='Registration Rejected'?'status-rejected':'status-archived')],[column('Account Information',[['Account Type',profile.role],['NIF',profile.nif],['Email',profile.email],['Mobile',profile.phone],['Address',profile.address]]),column('Audit Details',[['Date',profile.archive_date],['Status',profile.status],['Reason',profile.reason]])])),5);
        fill('tbody-fleet-arch',data.vehicles.map(vehicle=>pair('vehicle-'+vehicle.archive_key,vehicle.archive_date,[strong('VEH-'+vehicle.vehicle_id),identity(vehicle.owner_name,vehicle.owner_code),node('td',stamp(vehicle.archive_date)),status(vehicle.status,vehicle.status==='Blocked'?'status-sos':vehicle.status==='Registration Rejected'?'status-rejected':'status-archived')],[column('Vehicle Information',[['Plate',vehicle.license_plate],['Vehicle',[vehicle.brand,vehicle.model].filter(Boolean).join(' ')],['Type',vehicle.type_name],['Owner',vehicle.owner_name]]),column('Audit Details',[['Date',vehicle.archive_date],['Status',vehicle.status],['Reason',vehicle.reason],['Approval',vehicle.approval_status],['Operational Status',vehicle.operational_status]])])),5);
        const financial=[];
        for(const payment of data.inbound){const date=payment.paid_at,method={card:'Card',mbway:'MB WAY',paypal:'PayPal',multibanco:'Multibanco'}[payment.payment_method]||payment.payment_method;financial.push(pair('inbound-'+payment.payment_id,date,[strong('#TXN-IN-'+payment.payment_id),identity(payment.client_company||payment.client_name,'CLI-'+payment.client_id),status('Inbound','type-inbound'),strong(money(payment.amount)),status((payment.payment_status==='approved'?'Cleared':payment.payment_status==='refunded'?'Refunded':'Recorded')+' · '+stamp(date),payment.payment_status==='approved'?'status-ok':'status-archived')],[column('Transaction Details',[['Date Processed',date],['Method',method],['Client ID','CLI-'+payment.client_id],['Related Order','#ORD-'+payment.order_id],['Regime',payment.service_type],['Reference',payment.transaction_reference],['Payment Details',payment.transaction_details]]),column('Financial Breakdown',[['Courier Allocation',payment.courier_amount===null?null:money(payment.courier_amount)],['Platform Commission',payment.comission_amount===null?null:money(payment.comission_amount)],['Total Received',money(payment.amount)]])],'Inbound'));}
        for(const payout of data.outbound){const actions=column('Payout Statement',[]),button=node('button','Download Statement','btn btn-view');button.type='button';button.addEventListener('click',()=>download('TrustPort-payout-'+payout.payout_id+'.csv',[['Payout ID','Courier','Period','Order','Gross EUR','Fee EUR','Net EUR'],...payout.orders.map(order=>[payout.payout_id,payout.courier_name,payout.period,order.order_id,(order.gross_cents/100).toFixed(2),(order.fee_cents/100).toFixed(2),(order.net_cents/100).toFixed(2)])]));actions.append(button);financial.push(pair('outbound-'+payout.payout_id,payout.processed_at,[strong('#TXN-OUT-'+payout.payout_id),identity(payout.courier_name,'COU-'+payout.courier_id),status('Outbound','type-outbound'),strong(money(payout.net_cents/100)),status('Settled · '+payout.processed_at,'status-ok')],[column('Payout Details',[['Date Processed',payout.processed_at],['Cycle',payout.period],['Courier ID','COU-'+payout.courier_id],['Processed By','STF-'+payout.processed_by],['Related Orders',payout.orders.map(order=>'#ORD-'+order.order_id).join(', ')]]),column('Financial Breakdown',[['Deliveries Earned',money(payout.gross_cents/100)],['Platform Fee ('+feeRate(payout.fee_cents,payout.gross_cents)+')',money(payout.fee_cents/100)],['Total Transferred',money(payout.net_cents/100)]]),actions],'Outbound'));}
        financial.sort((a,b)=>b[0].dataset.archiveDate.localeCompare(a[0].dataset.archiveDate));fill('tbody-payments-archive',financial,6);window.filterStaffArchive();
    }
    window.exportStaffArchive=()=>{const table=view.querySelector('.tab-content.active table');if(!table)return;const rows=[[...table.querySelectorAll('thead th')].map(cell=>cell.textContent.trim()),...[...table.querySelectorAll('.main-row')].filter(row=>row.style.display!=='none').map(row=>[...row.cells].map(cell=>cell.textContent.trim()))];download('TrustPort-archive.csv',rows);};
    window.refreshStaffArchive=async()=>{
        if(loading)return;loading=true;
        try{const response=await fetch('backend/api/orders.php?action=staff_archive',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load archive.');const next=JSON.stringify(data);if(next!==signature){render(data);signature=next;}feedback.hidden=true;}
        catch(error){feedback.textContent=error.message+' Displayed records may be out of date.';feedback.hidden=false;}
        finally{loading=false;}
    };
    for(const id of ['archive-date-start','archive-date-end'])document.getElementById(id).addEventListener('change',window.filterStaffArchive);
    window.refreshStaffArchive();setInterval(()=>{if(!document.hidden)window.refreshStaffArchive();},3000);window.addEventListener('focus',window.refreshStaffArchive);document.addEventListener('visibilitychange',()=>{if(!document.hidden)window.refreshStaffArchive();});
})();

// Homepage contact messages: SQL is the source of the Helpdesk list.
(function setupMenuQuestions() {
    const body = document.getElementById('tbody-tickets');
    if (!body) return;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    let loading = false, saving = false, snapshot = null;
    async function refresh() {
        if (loading || saving || document.hidden) return;
        loading = true;
        try {
            const response = await fetch('backend/api/helpdesk.php', {cache:'no-store'});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Could not load questions.');
            const next = JSON.stringify(data.questions);
            if (next === snapshot) return;
            const expanded = new Set([...body.querySelectorAll('.details-row')].filter(row => row.classList.contains('active')).map(row => row.id));
            const drafts = new Map([...body.querySelectorAll('textarea')].map(input => [input.dataset.question, input.value]));
            body.innerHTML = data.questions.map(q => {
                const id = 'details-menu-question-' + Number(q.question_id);
                return `<tr class="main-row" data-question="${Number(q.question_id)}">
                  <td style="font-weight:600;color:#64748b">#TK-${Number(q.question_id)}</td>
                  <td><span class="badge ${q.status !== 'pending' ? 'ticket-resolved' : 'ticket-pending'}">${q.status === 'answered' ? 'answered' : q.status === 'resolved' ? 'Resolved' : 'Awaiting Reply'}</span></td>
                  <td><strong>${escape(q.sender_name)}</strong> (${escape(q.sender_email)})</td>
                  <td><span class="badge">Menu question</span></td><td><span class="priority-normal">Normal</span></td><td>${escape(q.created_at)}</td></tr>
                  <tr class="details-row" id="${id}"><td colspan="6" style="padding:0"><div class="details-content" style="align-items:flex-start">
                    <div class="details-column" style="flex:1.2"><h4>Message History</h4>
                      <div style="display:flex;gap:15px;align-items:flex-start"><div style="width:40px;height:40px;background-color:#e2e8f0;border-radius:50%;display:flex;justify-content:center;align-items:center;font-weight:bold;color:#475569">${escape(q.sender_name.slice(0,2).toUpperCase())}</div>
                      <div style="flex:1"><p style="margin:0;font-size:12px;color:#64748b;font-weight:600">${escape(q.sender_name)} submitted via Website:</p><div class="ticket-message-box" style="white-space:pre-wrap;overflow-wrap:anywhere">${escape(q.message)}</div></div></div>
                    </div><div class="details-column" style="flex:1;border-left:1px solid #e2e8f0;padding-left:30px">${q.status === 'answered' ? `<h4>Reply (Helpdesk)</h4><p style="font-size:12px;color:#64748b">${escape(q.answered_at)}</p><div class="ticket-message-box" style="white-space:pre-wrap;overflow-wrap:anywhere">${escape(q.reply)}</div>` : `<h4>Send Reply (Helpdesk)</h4><textarea class="form-control" rows="5" maxlength="5000" data-question="${Number(q.question_id)}" placeholder="Write your professional reply here..."></textarea><button class="btn btn-send" style="width:100%" type="button">Enviar</button><p class="reply-feedback" role="status"></p>`}</div>
                  </div></td></tr>`;
            }).join('') || '<tr><td colspan="6">No questions received.</td></tr>';
            body.querySelectorAll('.main-row').forEach(row => row.addEventListener('click', () => toggleDetails('details-menu-question-' + row.dataset.question)));
            data.questions.forEach(q => {
                const row = document.getElementById('details-menu-question-' + q.question_id);
                if (expanded.has(row.id)) row.classList.add('active');
                const input = row.querySelector('textarea');
                if (!input) return;
                input.value = drafts.get(String(q.question_id)) || '';
                const button = row.querySelector('button'), feedback = row.querySelector('.reply-feedback');
                button.addEventListener('click', async () => {
                    if (saving) return;
                    if (!input.value.trim()) { feedback.textContent = 'Please write a reply before sending.'; return; }
                    saving = true; button.disabled = true; feedback.textContent = 'Saving...';
                    try {
                        const response = await fetch('backend/api/helpdesk.php?action=reply', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({question_id:Number(q.question_id),reply:input.value})});
                        const result = await response.json();
                        if (!response.ok || !result.ok) throw new Error(result.error || 'Could not save your reply.');
                        saving = false;
                        await refresh();
                    } catch (error) { feedback.textContent = error.message; }
                    finally { saving = false; button.disabled = false; }
                });
            });
            snapshot = next;
            if (document.getElementById('search-tickets')?.value) filterTable('search-tickets','tbody-tickets');
        } catch (error) {
            if (snapshot === null) { body.replaceChildren(); const cell = body.insertRow().insertCell(); cell.colSpan=6; cell.textContent=error.message; }
        } finally { loading = false; }
    }
    window.refreshStaffHelpdesk = refresh;
    refresh(); setInterval(refresh, 3000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
})();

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
