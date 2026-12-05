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
  })
  .catch(() => window.location.replace('Login_Staff_HTML.html'));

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
    document.querySelectorAll('.view-section').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.sidebar .menu-item').forEach(el => el.classList.remove('active'));
    
    document.getElementById(viewId).classList.add('active');
    element.classList.add('active');

    const sosBanner = document.getElementById('global-sos-banner');
    if(viewId === 'view-operations') {
        sosBanner.style.display = 'block';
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
        
        if (type === currentFilter && fullText.includes(filter)) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
            if (detailsRow) detailsRow.classList.remove('active');
        }
    });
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
}

function filterTableSearchFinArch(inputId, tbodyId) {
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
                ${docButton('Registration', v.registration_doc)}
                ${docButton('Insurance', v.insurance_expiry_doc)}
                ${docButton('Inspection', v.inspection_expiry_doc)}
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
    let profile = null;

    function setFeedback(message, type) {
        feedback.className = 'profile-feedback' + (type ? ' ' + type : '');
        feedback.textContent = message;
    }

    function paintIdentity() {
        document.querySelectorAll('[data-user-name]').forEach(node => { node.textContent = profile.name; });
        document.querySelectorAll('[data-user-role]').forEach(node => { node.textContent = profile.role_label; });
        document.querySelectorAll('[data-user-code]').forEach(node => { node.textContent = profile.code; });
        document.querySelectorAll('[data-user-initials]').forEach(node => { node.textContent = initials(profile.name); });
    }

    function fillForm() {
        ['name', 'email', 'phone', 'iban', 'nif'].forEach(key => { if (field(key)) field(key).value = profile[key] || ''; });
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
        const changing = Boolean(current || next || confirmation);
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
        if (!validate()) { setFeedback('Please correct the highlighted fields.', 'error'); return; }
        const body = {};
        ['name', 'email', 'phone', 'iban', ...passwordFields].forEach(key => { if (field(key)) body[key] = key.endsWith('password') ? field(key).value : field(key).value.trim(); });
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

    load();
})();
// Live staff fleet directory. Database values are rendered as text, never HTML.
(() => {
    const body=document.getElementById('tbody-fleet-dir');if(!body)return;
    const view=document.getElementById('view-fleet'),feedback=document.getElementById('staff-fleet-feedback');
    const node=(tag,text,cls)=>{const element=document.createElement(tag);if(text!=null)element.textContent=text;if(cls)element.className=cls;return element;};
    let loading=false,signature=null;
    const badge=(text,cls)=>node('span',text,'badge '+cls);
    const statusClass=status=>status==='Available'?'status-ok':status==='Blocked'?'status-sos':status==='In Service'?'status-transit':'status-archived';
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
        const opened=body.querySelector('.details-row.active')?.id,fragment=document.createDocumentFragment();
        for(const entry of data.rows){
            const row=node('tr',null,'main-row'+(entry.status==='Blocked'?' row-sos':'')),details=node('tr',null,'details-row');
            row.dataset.type=entry.business_model;row.dataset.status=entry.status;details.id='live-fleet-'+entry.key;
            if(details.id===opened)details.classList.add('active');
            const toggle=node('button','▾');toggle.type='button';toggle.setAttribute('aria-label','View '+entry.name);toggle.setAttribute('aria-controls',details.id);toggle.setAttribute('aria-expanded',String(details.id===opened));
            const first=node('td');first.append(toggle);const name=node('td');name.append(node('strong',entry.name),node('span',entry.code,'client-id'));
            const model=node('td');model.append(badge(entry.business_model,entry.business_model==='Fleet Company'?'type-company':entry.business_model==='Affiliate'?'type-affiliate':'type-independent'));
            const count=node('td',entry.vehicles.length+' Vehicle(s) Registered'+(entry.business_model==='Affiliate'?' · Company fleet':''));const status=node('td');status.append(badge(entry.status,statusClass(entry.status)));row.append(first,name,model,count,status);
            row.addEventListener('click',()=>{toggleDetails(details.id);body.querySelectorAll('.main-row button').forEach(button=>button.setAttribute('aria-expanded',String(document.getElementById(button.getAttribute('aria-controls')).classList.contains('active'))));});
            const cell=node('td');cell.colSpan=5;const panel=node('div',null,'details-content staff-fleet-details');
            for(const [label,value] of [['Email',entry.email],['Phone',entry.phone],['Address',entry.address],['Company',entry.company_name],['Approved couriers',entry.courier_count]])if(value!=null&&value!==''){const line=node('p');line.append(node('strong',label+': '),document.createTextNode(String(value)));panel.append(line);}
            panel.append(node('h4','Registered vehicles'));
            if(!entry.vehicles.length)panel.append(node('p','No registered vehicles.'));
            for(const vehicle of entry.vehicles){
                const item=node('div',null,'vehicle-row'),info=node('div');info.append(node('strong',[vehicle.brand,vehicle.model].filter(Boolean).join(' ')||vehicle.type_name));
                info.append(node('p',vehicle.license_plate+' · VEH-'+vehicle.vehicle_id+' · '+vehicle.max_weight_kg+' kg / '+vehicle.max_vol_m3+' m³'));
                info.append(node('p','Approval: '+vehicle.approval_status+' · Operational status: '+vehicle.operational_status));
                for(const [label,path] of [['Registration',vehicle.registration_doc],['Insurance',vehicle.insurance_expiry_doc],['Inspection',vehicle.inspection_expiry_doc]]){
                    if(typeof path!=='string'||!/^backend\/(?:api\/vehicle_document\.php\?|uploads\/)/.test(path))continue;
                    const link=node('a',label+' document');link.href=path;link.target='_blank';link.rel='noopener';link.style.marginRight='16px';info.append(link);
                }
                item.append(info);panel.append(item);
            }
            cell.append(panel);details.append(cell);fragment.append(row,details);
        }
        const empty=node('tr');empty.dataset.fleetEmpty='';const cell=node('td','No matching approved companies or couriers.');cell.colSpan=5;empty.append(cell);fragment.append(empty);body.replaceChildren(fragment);
        for(const element of view.querySelectorAll('[data-fleet-count]'))element.textContent=data.counts[element.dataset.fleetCount]??0;
        window.staffFleetFilter();
    }
    async function load(){
        if(loading)return;loading=true;
        try{const response=await fetch('backend/api/fleet.php',{cache:'no-store'}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load fleet data.');const next=JSON.stringify([data.rows,data.counts]);if(signature!==next){render(data);signature=next;}feedback.textContent='Updated '+new Date().toLocaleTimeString('en-GB')+' · Automatically refreshed every 5 seconds.';}
        catch(error){feedback.textContent=error.message+' Displayed data may be out of date.';}
        finally{loading=false;}
    }
    load();setInterval(()=>{if(!document.hidden)load();},5000);
    window.addEventListener('focus',load);document.addEventListener('visibilitychange',()=>{if(!document.hidden)load();});
})();
