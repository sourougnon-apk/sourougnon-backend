var allPages = [
    {id:'dashboard', label:'Dashboard'},
    {id:'agent-space', label:'Mon Espace'},
    {id:'chef-agence', label:'Chef agence'},
    {id:'agents', label:'Agents'},
    {id:'debiteurs', label:'Debiteurs'},
    {id:'suivi', label:'Suivi'},
    {id:'caisse', label:'Caisse'},
    {id:'stocks', label:'Stocks'},
    {id:'produits', label:'Produits'},
    {id:'ventes', label:'Ventes'},
    {id:'comptant', label:'Ventes Comptant'},
    {id:'alertes', label:'Alertes'},
    {id:'parametres', label:'Parametres'},
    {id:'comptabilite', label:'Comptabilite'},
    {id:'statistiques', label:'Statistiques'},
    {id:'notifications', label:'Notifications'},
    {id:'rapports', label:'Rapports'}
];

function loadParametres(c) {
    c.innerHTML = '<div class="fade-in space-y-6">' +
        '<h3 class="text-xl font-bold">Paramètres</h3>' +
        '<div class="panel max-w-md">' +
            '<h3>Mon compte</h3>' +
            '<p class="text-sm text-muted mt-1 mb-4">Modifiez votre mot de passe personnel.</p>' +
            '<form onsubmit="changeOwnPassword(event)" class="space-y-3">' +
                '<input type="password" id="own-password" placeholder="Nouveau mot de passe" required class="w-full px-4 py-2.5 border border-slate-200 rounded-xl text-sm">' +
                '<input type="password" id="own-password-confirm" placeholder="Confirmer le mot de passe" required class="w-full px-4 py-2.5 border border-slate-200 rounded-xl text-sm">' +
                '<div id="param-msg"></div>' +
                '<button type="submit" class="w-full bg-accent text-white px-4 py-2.5 rounded-xl text-sm font-semibold hover:bg-blue-700">Modifier le mot de passe</button>' +
            '</form>' +
        '</div>' +
        '<div class="panel">' +
            '<h3>Mes agents</h3>' +
            '<p class="text-sm text-muted mt-1 mb-4">Suspendre ou réactiver un agent de votre agence.</p>' +
            '<div class="table-wrapper"><table><thead><tr><th>Nom</th><th>Email</th><th>Statut</th><th>Actions</th></tr></thead>' +
            '<tbody id="agents-tbody"><tr><td colspan="4" class="text-center text-muted py-4">Chargement...</td></tr></tbody></table></div>' +
        '</div>' +
    '</div>';
    loadAgentsForParametres();
}

function loadAgentsForParametres() {
    apiFetch('/agents').then(function(agents) {
        var t = document.getElementById('agents-tbody');
        if (!t) return;
        if (!agents || agents.length === 0) {
            t.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-4">Aucun agent</td></tr>';
            return;
        }
        t.innerHTML = agents.map(function(x) {
            var nom = (x.nom || '') + ' ' + (x.prenom || '');
            var nomSafe = nom.replace(/'/g, "\\'");
            return '<tr>' +
                '<td class="font-medium text-xs">' + (x.nom || '') + ' ' + (x.prenom || '') + '</td>' +
                '<td class="text-xs">' + (x.email || '') + '</td>' +
                '<td><span class="badge ' + (x.actif ? 'badge-success' : 'badge-danger') + '">' + (x.actif ? 'Actif' : 'Inactif') + '</span></td>' +
                '<td><div class="flex gap-2">' +
                    '<button onclick="openPasswordModal(\'' + x.uuid + '\',\'' + nomSafe + '\')" class="text-amber-600 text-xs">MDP</button>' +
                    '<button onclick="openSuspendreModal(\'' + x.uuid + '\',\'' + nomSafe + '\',' + x.actif + ')" class="text-xs font-medium ' + (x.actif ? 'text-red-600' : 'text-green-600') + '">' + (x.actif ? 'Suspendre' : 'Réactiver') + '</button>' +
                '</div></td>' +
            '</tr>';
        }).join('');
    }).catch(function() {
        var t = document.getElementById('agents-tbody');
        if (t) t.innerHTML = '<tr><td colspan="4" class="text-center text-red-600 py-4">Erreur de chargement</td></tr>';
    });
}




function openPasswordModal(uuid, nom) {
    var html = '<div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" id="pwd-modal-overlay" onclick="if(event.target===this)closePasswordModal()">';
    html += '<div class="bg-white rounded-2xl p-6 w-full max-w-sm shadow-2xl fade-in">';
    html += '<h3 class="text-lg font-bold mb-2">Modifier le mot de passe</h3>';
    html += '<p class="text-sm text-muted mb-4">Utilisateur : <strong>' + nom + '</strong></p>';
    html += '<input type="password" id="modal-new-pwd" placeholder="Nouveau mot de passe" class="w-full px-4 py-2.5 border border-slate-200 rounded-xl text-sm mb-3">';
    html += '<div class="flex gap-3"><button onclick="closePasswordModal()" class="flex-1 px-4 py-2.5 border border-slate-200 rounded-xl text-sm">Annuler</button>';
    html += '<button onclick="submitPasswordChange(\''+uuid+'\')" class="flex-1 px-4 py-2.5 bg-accent text-white rounded-xl text-sm font-semibold">Enregistrer</button></div>';
    html += '</div></div>';
    
    var existing = document.getElementById('pwd-modal-overlay');
    if(existing) existing.remove();
    document.body.insertAdjacentHTML('beforeend', html);
}

function closePasswordModal() {
    var el = document.getElementById('pwd-modal-overlay');
    if(el) el.remove();
}

function submitPasswordChange(uuid) {
    var pwd = document.getElementById('modal-new-pwd').value;
    if(!pwd) { showAlert('Veuillez saisir un mot de passe.'); return; }
    apiFetch('/agents/'+uuid, {method:'PUT', body:JSON.stringify({password:pwd})}).then(function(r){
        if(r.success) { closePasswordModal(); showAlert('Mot de passe modifie'); }
    });
}

// === MODAL SUSPENDRE ===
function openSuspendreModal(uuid, nom, actif) {
    var action = actif ? 'Suspendre' : 'Reactivation';
    var html = '<div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" id="susp-modal-overlay" onclick="if(event.target===this)closeSuspendreModal()">';
    html += '<div class="bg-white rounded-2xl p-6 w-full max-w-sm shadow-2xl fade-in text-center">';
    html += '<div class="text-4xl mb-3">'+(actif?'🔒':'🔓')+'</div>';
    html += '<h3 class="text-lg font-bold mb-2">' + action + ' l\'utilisateur ?</h3>';
    html += '<p class="text-sm text-muted mb-6"><strong>' + nom + '</strong> sera ' + (actif ? 'bloque et ne pourra plus se connecter' : 'debloque et pourra se reconnecter') + '.</p>';
    html += '<div class="flex gap-3"><button onclick="closeSuspendreModal()" class="flex-1 px-4 py-2.5 border border-slate-200 rounded-xl text-sm">Annuler</button>';
    html += '<button onclick="submitSuspendre(\''+uuid+'\','+actif+')" class="flex-1 px-4 py-2.5 '+(actif?'bg-red-600':'bg-green-600')+' text-white rounded-xl text-sm font-semibold">Confirmer</button></div>';
    html += '</div></div>';
    
    var existing = document.getElementById('susp-modal-overlay');
    if(existing) existing.remove();
    document.body.insertAdjacentHTML('beforeend', html);
}

function closeSuspendreModal() {
    var el = document.getElementById('susp-modal-overlay');
    if(el) el.remove();
}

function submitSuspendre(uuid, actif) {
    apiFetch('/agents/'+uuid, {method:'PUT', body:JSON.stringify({actif:!actif})}).then(function(r){
        if(r.success) { closeSuspendreModal(); loadAgentsForParametres(); }
    });
}


function changeOwnPassword(e){e.preventDefault();var p1=document.getElementById('own-password').value;var p2=document.getElementById('own-password-confirm').value;var m=document.getElementById('param-msg');if(p1!==p2){m.innerHTML='<p class="text-red-600 text-sm">Les mots de passe ne correspondent pas.</p>';return;}apiFetch('/auth/change-password',{method:'POST',body:JSON.stringify({password:p1})}).then(function(){m.innerHTML='<p class="text-green-600 text-sm">Mot de passe modifie.</p>';document.getElementById('own-password').value='';document.getElementById('own-password-confirm').value='';});}
