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

// --- BASE DE DADOS SIMULADA DOS 15 FUNCIONÁRIOS ---
const employeesData = [
    { id: 1, empCode: "#EMP-001", name: "Manuel Silva Fernandes", email: "manuel.silva@trustport.pt", phone: "912345678", nif: "123456789", nss: "12009876543", dob: "1984-05-14", role: "Platform Maintenance Technician", salary: 1950.00, iban: "PT50003300001234567890123", contractType: "sem_termo", vacationDays: 22, vacationTaken: 8, vacationDates: "05/05/2026 to 12/05/2026 (5 days) | 10/08/2026 to 24/08/2026 (9 days)" },
    { id: 2, empCode: "#EMP-002", name: "Beatriz Maria Santos", email: "beatriz.santos@trustport.pt", phone: "923456789", nif: "214365879", nss: "12009876544", dob: "1990-11-20", role: "Logistics and Routes Manager", salary: 1850.00, iban: "PT50003300002345678901234", contractType: "sem_termo", vacationDays: 22, vacationTaken: 4, vacationDates: "01/06/2026 to 05/06/2026 (4 days)" },
    { id: 3, empCode: "#EMP-003", name: "João Pedro Oliveira", email: "joao.oliveira@trustport.pt", phone: "934567890", nif: "235689147", nss: "12009876545", dob: "1988-03-15", role: "Traffic and GPS Coordinator", salary: 1650.00, iban: "PT50003300003456789012345", contractType: "sem_termo", vacationDays: 22, vacationTaken: 12, vacationDates: "01/08/2026 to 15/08/2026 (12 days)" },
    { id: 4, empCode: "#EMP-004", name: "Carla Sofia Ribeiro", email: "carla.ribeiro@trustport.pt", phone: "965432109", nif: "247896325", nss: "12009876546", dob: "1993-07-22", role: "Customer Support Specialist", salary: 1350.00, iban: "PT50003300004567890123456", contractType: "a_termo_certo", vacationDays: 22, vacationTaken: 0, vacationDates: "No leave periods scheduled" },
    { id: 5, empCode: "#EMP-005", name: "Rui Miguel Costa", email: "rui.costa@trustport.pt", phone: "918765432", nif: "258147369", nss: "12009876547", dob: "1982-09-30", role: "SOS Assistance and Safety Coordinator", salary: 1700.00, iban: "PT50003300005678901234567", contractType: "sem_termo", vacationDays: 22, vacationTaken: 10, vacationDates: "10/07/2026 to 24/07/2026 (10 days)" },
    { id: 6, empCode: "#EMP-006", name: "Sofia Alexandre Martins", email: "sofia.martins@trustport.pt", phone: "929876543", nif: "269358147", nss: "12009876548", dob: "1995-12-05", role: "Sustainability Manager", salary: 1900.00, iban: "PT50003300006789012345678", contractType: "sem_termo", vacationDays: 22, vacationTaken: 7, vacationDates: "01/09/2026 to 09/09/2026 (7 days)" },
    { id: 7, empCode: "#EMP-007", name: "Diogo José Pereira", email: "diogo.pereira@trustport.pt", phone: "931234567", nif: "271482935", nss: "12009876549", dob: "1986-04-18", role: "Onboarding and Partnerships Manager", salary: 1550.00, iban: "PT50003300007890123456789", contractType: "sem_termo", vacationDays: 22, vacationTaken: 14, vacationDates: "01/08/2026 to 18/08/2026 (14 days)" },
    { id: 8, empCode: "#EMP-008", name: "Inês Filipa Neto", email: "ines.neto@trustport.pt", phone: "962345678", nif: "283917462", nss: "12009876550", dob: "1991-08-25", role: "Financial and Billing Analyst", salary: 1900.00, iban: "PT50003300008901234567890", contractType: "sem_termo", vacationDays: 22, vacationTaken: 6, vacationDates: "15/06/2026 to 22/06/2026 (6 days)" },
    { id: 9, empCode: "#EMP-009", name: "Gonçalo André Carvalho", email: "goncalo.carvalho@trustport.pt", phone: "913456789", nif: "294826153", nss: "12009876551", dob: "1998-01-10", role: "Route Optimization Analyst", salary: 1250.00, iban: "PT50003300009012345678901", contractType: "a_termo_certo", vacationDays: 22, vacationTaken: 2, vacationDates: "02/01/2026 to 03/01/2026 (2 days)" },
    { id: 10, empCode: "#EMP-010", name: "Mariana Rosa Pinho", email: "mariana.pinho@trustport.pt", phone: "924567890", nif: "215487369", nss: "12009876552", dob: "1992-06-12", role: "Human Resources Specialist", salary: 1600.00, iban: "PT50003300000123456789012", contractType: "sem_termo", vacationDays: 22, vacationTaken: 11, vacationDates: "10/08/2026 to 23/08/2026 (11 days)" },
    { id: 11, empCode: "#EMP-011", name: "Tiago Alexandre Lopes", email: "tiago.lopes@trustport.pt", phone: "935678901", nif: "226598471", nss: "12009876553", dob: "1994-10-08", role: "Operational Support Specialist", salary: 1300.00, iban: "PT50003300011234567890123", contractType: "sem_termo", vacationDays: 22, vacationTaken: 13, vacationDates: "01/07/2026 to 16/07/2026 (13 days)" },
    { id: 12, empCode: "#EMP-012", name: "Catarina Isabel Marques", email: "catarina.marques@trustport.pt", phone: "966789012", nif: "237609582", nss: "12009876554", dob: "1989-02-28", role: "Process Specialist and Designer", salary: 1800.00, iban: "PT50003300021234567890123", contractType: "sem_termo", vacationDays: 22, vacationTaken: 9, vacationDates: "01/09/2026 to 12/09/2026 (9 days)" },
    { id: 13, empCode: "#EMP-013", name: "Nuno Miguel Henriques", email: "nuno.henriques@trustport.pt", phone: "917890123", nif: "248710693", nss: "12009876555", dob: "1987-07-04", role: "Systems / IT Developer", salary: 2200.00, iban: "PT50003300031234567890123", contractType: "sem_termo", vacationDays: 22, vacationTaken: 5, vacationDates: "20/04/2026 to 26/04/2026 (5 days)" },
    { id: 14, empCode: "#EMP-014", name: "Patricia Alexandra Fonte", email: "patricia.fonte@trustport.pt", phone: "928901234", nif: "259821704", nss: "12009876556", dob: "1996-03-19", role: "Data and BI Analyst", salary: 1400.00, iban: "PT50003300041234567890123", contractType: "a_termo_certo", vacationDays: 22, vacationTaken: 15, vacationDates: "01/08/2026 to 20/08/2026 (15 days)" },
    { id: 15, empCode: "#EMP-015", name: "Pedro Henrique Almeida", email: "pedro.almeida@trustport.pt", phone: "939012345", nif: "260932815", nss: "12009876557", dob: "1983-09-11", role: "Rapid SOS Assistance Technician", salary: 1500.00, iban: "PT50003300051234567890123", contractType: "sem_termo", vacationDays: 22, vacationTaken: 7, vacationDates: "05/10/2026 to 13/10/2026 (7 days)" }
];

// ID do funcionário atualmente selecionado no formulário
let currentEditingId = 1;

// --- NAVEGAÇÃO ENTRE SEPARADORES (TABS) ---
function switchTab(event, tabId) {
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

function loadEmployeeData(empId) {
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
    if (bannerCode) bannerCode.innerText = `${emp.empCode} · Human Resources Record`;

    if (photoFallback) {
        const initials = emp.name.split(' ').map(n => n[0]).slice(0, 2).join('');
        photoFallback.innerText = initials;
        photoFallback.style.display = 'none';
    }

    if (photoImg) {
        photoImg.style.display = 'block';
        const formattedId = String(emp.id).padStart(3, '0');
        photoImg.src = emp.customPhoto || `fotos_staff/EMP${formattedId}.jpeg`;
    }

    // Preencher campos do formulário
    document.getElementById('emp-name').value = emp.name;
    document.getElementById('emp-email').value = emp.email;
    document.getElementById('emp-phone').value = emp.phone;
    document.getElementById('emp-nif').value = emp.nif;
    document.getElementById('emp-nss').value = emp.nss;
    document.getElementById('emp-dob').value = emp.dob;
    
    document.getElementById('emp-role').value = emp.role;
    document.getElementById('emp-salary').value = emp.salary.toFixed(2);
    document.getElementById('emp-iban').value = emp.iban;
    document.getElementById('emp-contract-type').value = emp.contractType;
    
    document.getElementById('emp-vacation-days').value = emp.vacationDays;
    document.getElementById('emp-vacation-taken').value = emp.vacationTaken;
    document.getElementById('emp-vacation-remaining').value = emp.vacationDays - emp.vacationTaken;
    document.getElementById('emp-vacation-dates').value = emp.vacationDates;

    // Limpar avisos antigos ao mudar de funcionário
    clearErrors();
}

// --- CÁLCULO DINÂMICO DE FÉRIAS ---
function calculateRemainingVacation() {
    const totalDays = parseInt(document.getElementById('emp-vacation-days').value) || 22;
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
function validateAndSubmitEmployee(event) {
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
    if (parseFloat(salaryInput.value) < 820) {
        showFieldError(salaryInput, 'error-salary', 'The salary cannot be below the minimum wage.');
        isValid = false;
    }

    if (!isValid) {
        alertBox.className = 'alert-box error';
        alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Please correct the form errors before saving.';
        alertBox.style.display = 'block';
    } else {
        // Atualizar os dados do objeto em memória
        const emp = employeesData.find(e => e.id === currentEditingId);
        if (emp) {
            emp.name = nameInput.value.trim();
            emp.email = emailInput.value.trim();
            emp.phone = phoneInput.value.trim();
            emp.nif = nifInput.value.trim();
            emp.salary = parseFloat(salaryInput.value);
            emp.vacationTaken = parseInt(document.getElementById('emp-vacation-taken').value) || 0;
        }

        alertBox.className = 'alert-box success';
        alertBox.innerHTML = `<i class="fa-solid fa-circle-check"></i> Employee record for ${nameInput.value} updated successfully!`;
        alertBox.style.display = 'block';
        alert(`Data for ${nameInput.value} updated successfully in the system!`);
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

// --- LÓGICA DO MÓDULO DE CONVERSAS & INTEGRAÇÃO COM ORGANOGRAMA ---
let activeChatEmpId = 2; // Começa na conversa da Beatriz Maria Santos (ID 2)

// Histórico real de conversas (apenas quem tem mensagens aqui aparece na barra lateral)
const chatHistories = {
    2: [
        { type: "incoming", text: "Good morning, can you confirm that today's B2B cargo consolidation is complete?", time: "10:30" },
        { type: "outgoing", text: "Confirmed, Beatriz. The 3 trucks have already departed on the optimized GPS route.", time: "10:35" },
        { type: "incoming", text: "Perfect! The Lisbon–Porto route was completed successfully.", time: "10:42" }
    ],
    7: [
        { type: "incoming", text: "Hello! I have reviewed the documents of the 4 new couriers registered this morning.", time: "09:10" },
        { type: "incoming", text: "I need help with the delivery address for #892.", time: "09:15" }
    ],
    4: [
        { type: "incoming", text: "B2B support report sent.", time: "Yesterday" }
    ]
};

// Renderiza a barra lateral com a foto e o histórico dos colaboradores
function renderChatSidebar() {
    const chatList = document.getElementById('chat-list');
    if (!chatList) return;
    chatList.innerHTML = '';

    const activeIds = Object.keys(chatHistories)
        .map(Number)
        .filter(id => chatHistories[id] && chatHistories[id].length > 0);

    activeIds.forEach(empId => {
        const emp = employeesData.find(e => e.id === empId);
        if (!emp) return;

        const msgs = chatHistories[empId];
        const lastMsg = msgs[msgs.length - 1];
        const previewText = lastMsg.type === 'outgoing' ? `You: ${lastMsg.text}` : lastMsg.text;

        const formattedId = String(emp.id).padStart(3, '0');
        const photoPath = emp.customPhoto || `fotos_staff/EMP${formattedId}.jpeg`;

        const li = document.createElement('li');
        li.className = `chat-item ${empId === activeChatEmpId ? 'active' : ''}`;
        li.id = `chat-item-${empId}`;
        li.onclick = () => selectChat(empId);

        // Forçamos o layout em flex horizontal com estilos inline para evitar conflitos
        li.style.display = 'flex';
        li.style.alignItems = 'center';
        li.style.gap = '12px';

        li.innerHTML = `
            <div style="width: 40px; height: 50px; border-radius: 6px; overflow: hidden; flex-shrink: 0; border: 1px solid #dce5df; background: #fff;">
                <img src="${photoPath}" alt="${emp.name}" style="width: 100%; height: 100%; object-fit: cover; display: block;" onerror="this.src='https://ui-avatars.com/api/?name=${encodeURIComponent(emp.name)}&background=083e43&color=b9e6d2'">
            </div>
            <div style="flex: 1; min-width: 0;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2px;">
                    <strong style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 110px;">${emp.name}</strong>
                    <small style="color: #888; font-size: 11px;">${lastMsg.time}</small>
                </div>
                <p style="margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #666; font-size: 13px;">${previewText}</p>
            </div>
        `;
        chatList.appendChild(li);
    });
}

// Chamado ao clicar num membro do Staff no Organograma
function openStaffChat(empId) {
    switchTab(null, 'messages');
    selectChat(empId);

    const chatInput = document.getElementById('chat-input');
    if (chatInput) chatInput.focus();
}

// Selecionar e renderizar o painel da conversa à direita
function selectChat(empId) {
    const emp = employeesData.find(e => e.id === empId);
    if (!emp) return;

    activeChatEmpId = empId;
    renderChatSidebar();

    const formattedId = String(emp.id).padStart(3, '0');
    const photoPath = emp.customPhoto || `fotos_staff/EMP${formattedId}.jpeg`;

    // Se tiveres um elemento no cabeçalho do chat para a foto (ex: ID 'chat-active-avatar'), atualiza-o aqui:
    const activeAvatar = document.getElementById('chat-active-avatar');
    if (activeAvatar) {
        activeAvatar.src = photoPath;
    }

    document.getElementById('chat-active-name').innerText = `${emp.name} (${emp.empCode})`;
    document.getElementById('chat-active-role').innerText = emp.role;

    const chatBody = document.getElementById('chat-messages-body');
    chatBody.innerHTML = '';

    const history = chatHistories[empId] || [];

    if (history.length === 0) {
        chatBody.innerHTML = `
            <div class="empty-state" style="margin: auto;">
                <i class="fa-regular fa-paper-plane"></i>
                <p>There are no messages yet with <strong>${emp.name}</strong>.<br>Write below to start the conversation.</p>
            </div>
        `;
    } else {
        history.forEach(msg => {
            const msgDiv = document.createElement('div');
            msgDiv.className = `message ${msg.type}`;
            msgDiv.innerHTML = `<p>${msg.text}</p><span class="msg-time">${msg.time}</span>`;
            chatBody.appendChild(msgDiv);
        });
    }

    chatBody.scrollTop = chatBody.scrollHeight;
}

// Send nova mensagem (só agora a conversa passa a constar na barra lateral se for nova)
function sendMessage(event) {
    event.preventDefault();
    const input = document.getElementById('chat-input');
    const messageText = input.value.trim();

    if (messageText === '') return;

    const now = new Date();
    const timeString = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;

    if (!chatHistories[activeChatEmpId]) {
        chatHistories[activeChatEmpId] = [];
    }

    chatHistories[activeChatEmpId].push({
        type: 'outgoing',
        text: messageText,
        time: timeString
    });

    input.value = '';
    selectChat(activeChatEmpId);
}

// Pesquisar conversas na barra lateral do chat
function filterChats(query) {
    const term = query.toLowerCase();
    document.querySelectorAll('#chat-list .chat-item').forEach(item => {
        item.style.display = item.innerText.toLowerCase().includes(term) ? 'flex' : 'none';
    });
}

// Inicializar a lista de conversas e carregar a primeira conversa ativa ao abrir a página
document.addEventListener('DOMContentLoaded', () => {
    renderChatSidebar();
    selectChat(2);
});

// --- RENDERIZAR TABELA PRINCIPAL DE FUNCIONÁRIOS COM FOTOS ---
function renderEmployeesTable() {
    const tableBody = document.getElementById('employees-table-body');
    if (!tableBody) return;

    tableBody.innerHTML = '';

    employeesData.forEach(emp => {
        const formattedId = String(emp.id).padStart(3, '0');
        const photoPath = emp.customPhoto || `fotos_staff/EMP${formattedId}.jpeg`;

        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td style="text-align: center; vertical-align: middle; padding: 4px;">
                <img src="${photoPath}" alt="${emp.name}" style="width: 34px; height: 42px; object-fit: cover; border-radius: 4px; border: 1px solid #dce5df; display: block; margin: 0 auto;" onerror="this.src='https://ui-avatars.com/api/?name=${encodeURIComponent(emp.name)}&background=083e43&color=b9e6d2'">
            </td>
            <td><strong>${emp.empCode}</strong></td>
            <td>${emp.name}</td>
            <td>${emp.role}</td>
            <td>${emp.nif}</td>
            <td>${emp.salary.toLocaleString('en-GB', { minimumFractionDigits: 2 })} €</td>
            <td><span class="badge-status approved">${emp.vacationDays - emp.vacationTaken} Days</span></td>
            <td>
                <button class="btn-action edit" onclick="switchTab(null, 'profile'); loadEmployeeData(${emp.id});">
                    <i class="fa-solid fa-pen-to-square"></i> View / Edit
                </button>
            </td>
        `;
        tableBody.appendChild(tr);
    });
}
// --- DADOS DINÂMICOS DO DASHBOARD OPERACIONAL & FINANCEIRO ---
const dashboardPeriods = {
    today: {
        routes: "24",
        revenue: "1,890.00 €",
        ticket: "52.50 €",
        margin: "26.1%",
        started: 35,
        progress: 45,
        completed: 18,
        canceled: 2
    },
    week: {
        routes: "56",
        revenue: "12,420.00 €",
        ticket: "55.20 €",
        margin: "27.8%",
        started: 20,
        progress: 42,
        completed: 34,
        canceled: 4
    },
    month: {
        routes: "89",
        revenue: "48,750.00 €",
        ticket: "54.80 €",
        margin: "28.4%",
        started: 25,
        progress: 50,
        completed: 20,
        canceled: 5
    }
};

function updateDashboardPeriod(period, btnElement) {
    const data = dashboardPeriods[period];
    if (!data) return;

    // Atualizar estado visual dos botões de filtro
    document.querySelectorAll('.period-filter .filter-btn').forEach(btn => btn.classList.remove('active'));
    if (btnElement) btnElement.classList.add('active');

    // Atualizar KPIs
    document.getElementById('kpi-routes').innerText = data.routes;
    document.getElementById('fin-revenue').innerText = data.revenue;
    document.getElementById('fin-ticket').innerText = data.ticket;
    document.getElementById('fin-margin').innerText = data.margin;

    // Atualizar Barras de Status das Rotas
    document.getElementById('stat-started').innerText = `${data.started}%`;
    document.getElementById('bar-started').style.width = `${data.started}%`;

    document.getElementById('stat-progress').innerText = `${data.progress}%`;
    document.getElementById('bar-progress').style.width = `${data.progress}%`;

    document.getElementById('stat-completed').innerText = `${data.completed}%`;
    document.getElementById('bar-completed').style.width = `${data.completed}%`;

    document.getElementById('stat-canceled').innerText = `${data.canceled}%`;
    document.getElementById('bar-canceled').style.width = `${data.canceled}%`;
}

// Calcular automaticamente o total da massa salarial dos 15 funcionários ao carregar
function syncPayrollKPI() {
    const totalSalary = employeesData.reduce((sum, emp) => sum + emp.salary, 0);
    const payrollElem = document.getElementById('fin-payroll');
    if (payrollElem) {
        payrollElem.innerText = totalSalary.toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
    }
}

// Inicializar cálculo salarial assim que a página abre
document.addEventListener('DOMContentLoaded', syncPayrollKPI);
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
                <td>${esc(s.name)}</td>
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

    async function loadStaff() {
        try {
            const response = await fetch(`${API}?action=pending_staff`);
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Could not load the staff requests.');
            render(data.staff);
        } catch (error) {
            tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:20px;color:#b91c1c;">${esc(error.message)}</td></tr>`;
        }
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
            loadStaff();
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

    loadStaff();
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
        const group=document.createElement('div');group.className='profile-field';const caption=document.createElement('label'),input=document.createElement('input');input.className='form-control';input.name=name;input.id='my-profile-'+name;caption.htmlFor=input.id;caption.textContent=label;group.append(caption,input);grid.append(group);
    }
    if(form.elements.namedItem('nif')){form.elements.namedItem('nif').readOnly=false;form.elements.namedItem('nif').disabled=false;}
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
        ['name', 'email', 'phone', 'iban', 'nif', 'address', 'postal_code', 'city', ...passwordFields].forEach(key => { if (field(key)) body[key] = key.endsWith('password') ? field(key).value : field(key).value.trim(); });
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

// Pricing Settings: authenticated administrator, persisted in pricing_settings.
(() => {
    const form=document.getElementById('pricing-settings-form');if(!form)return;
    const fieldset=document.getElementById('pricing-settings-fields'),feedback=document.getElementById('pricing-feedback');
    const keys=['fee_base','rate_km','rate_kg','express_multiplier','platform_commission_percent'];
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
        version=pricing.setting_id;keys.forEach(key=>field(key).value=Number(pricing[key]).toFixed(2));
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
        try{const response=await fetch('backend/api/pricing.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not save pricing settings.');populate(data.pricing);message('Saved. New orders now use these rates and commission.','success');}
        catch(error){message(error.message,'error');}
        finally{busy=false;fieldset.disabled=false;}
    });
    document.querySelector('a[href="#pricing-settings"]').addEventListener('click',()=>{if(!dirty)load();});
    load();
    if(location.hash==='#pricing-settings')switchTab(null,'pricing-settings');
})();
