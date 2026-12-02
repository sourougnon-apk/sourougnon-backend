// Supervision Gérante - vues en lecture seule, sans actions d'écriture
// Objectif : voir les clients, ventes, agents de toutes les agences.

function loadSupervisionClients(c) {
    c.innerHTML = '<div class="fade-in space-y-6"><h3 class="text-xl font-bold">Supervision — Clients</h3>'
        + '<div class="panel"><div class="table-wrapper"><table>'
        + '<thead><tr><th>Code</th><th>Nom</th><th>Telephone</th><th>Agence</th><th>Agent</th></tr></thead>'
        + '<tbody id="sup-clients-tbody"><tr><td colspan="5" class="text-center text-muted py-4">Chargement...</td></tr></tbody>'
        + '</table></div></div></div>';
    apiFetch('/debiteurs').then(function(list) {
        var tb = document.getElementById('sup-clients-tbody');
        if (!tb) return;
        if (!list || list.length === 0) {
            tb.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">Aucun client.</td></tr>';
            return;
        }
        tb.innerHTML = list.map(function(x) {
            var ag = x.agence && x.agence.nom ? x.agence.nom : '--';
            var agt = x.agent && x.agent.nom ? (x.agent.nom + ' ' + (x.agent.prenom || '')) : '--';
            return '<tr><td class="font-mono text-xs">' + (x.code_client || '--') + '</td>'
                + '<td class="font-medium">' + x.nom + ' ' + (x.prenom || '') + '</td>'
                + '<td>' + (x.telephone || '--') + '</td>'
                + '<td>' + ag + '</td>'
                + '<td>' + agt + '</td></tr>';
        }).join('');
    }).catch(function(e) {
        var tb = document.getElementById('sup-clients-tbody');
        if (tb) tb.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">Erreur : ' + (e && e.message ? e.message : e) + '</td></tr>';
    });
}

function loadSupervisionVentes(c) {
    c.innerHTML = '<div class="fade-in space-y-6"><h3 class="text-xl font-bold">Supervision — Ventes</h3>'
        + '<div class="panel"><div class="table-wrapper"><table>'
        + '<thead><tr><th>Client</th><th>Agent</th><th>Montant</th><th>Paye</th><th>Statut</th><th>Date</th></tr></thead>'
        + '<tbody id="sup-ventes-tbody"><tr><td colspan="6" class="text-center text-muted py-4">Chargement...</td></tr></tbody>'
        + '</table></div></div></div>';
    apiFetch('/ventes').then(function(list) {
        var tb = document.getElementById('sup-ventes-tbody');
        if (!tb) return;
        if (!list || list.length === 0) {
            tb.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">Aucune vente.</td></tr>';
            return;
        }
        function f(v) { return new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'XOF', maximumFractionDigits: 0 }).format(v || 0); }
        tb.innerHTML = list.map(function(x) {
            var client = x.debiteur ? (x.debiteur.nom + ' ' + (x.debiteur.prenom || '')) : '--';
            var agent = x.agent ? (x.agent.nom + ' ' + (x.agent.prenom || '')) : '--';
            var badge = x.statut === 'termine' ? 'badge-success' : (x.statut === 'annule' ? 'badge-danger' : 'badge-warning');
            var paye = (x.total_paye !== undefined) ? x.total_paye : '--';
            return '<tr><td class="font-medium">' + client + '</td>'
                + '<td>' + agent + '</td>'
                + '<td>' + f(x.montant_total) + '</td>'
                + '<td>' + (paye === '--' ? '--' : f(paye)) + '</td>'
                + '<td><span class="badge ' + badge + '">' + (x.statut || '--') + '</span></td>'
                + '<td>' + (x.created_at ? new Date(x.created_at).toLocaleDateString('fr-FR') : '--') + '</td></tr>';
        }).join('');
    }).catch(function(e) {
        var tb = document.getElementById('sup-ventes-tbody');
        if (tb) tb.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">Erreur : ' + (e && e.message ? e.message : e) + '</td></tr>';
    });
}

function loadSupervisionAgents(c) {
    c.innerHTML = '<div class="fade-in space-y-6"><h3 class="text-xl font-bold">Supervision — Agents</h3>'
        + '<div class="panel"><div class="table-wrapper"><table>'
        + '<thead><tr><th>Nom</th><th>Email</th><th>Telephone</th><th>Agence</th><th>Statut</th></tr></thead>'
        + '<tbody id="sup-agents-tbody"><tr><td colspan="5" class="text-center text-muted py-4">Chargement...</td></tr></tbody>'
        + '</table></div></div></div>';
    apiFetch('/agents').then(function(list) {
        var tb = document.getElementById('sup-agents-tbody');
        if (!tb) return;
        if (!list || list.length === 0) {
            tb.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">Aucun agent.</td></tr>';
            return;
        }
        tb.innerHTML = list.map(function(x) {
            var ag = x.agence && x.agence.nom ? x.agence.nom : '--';
            return '<tr><td class="font-medium">' + x.nom + ' ' + (x.prenom || '') + '</td>'
                + '<td>' + (x.email || '--') + '</td>'
                + '<td>' + (x.telephone || '--') + '</td>'
                + '<td>' + ag + '</td>'
                + '<td><span class="badge ' + (x.actif ? 'badge-success' : 'badge-danger') + '">' + (x.actif ? 'Actif' : 'Inactif') + '</span></td></tr>';
        }).join('');
    }).catch(function(e) {
        var tb = document.getElementById('sup-agents-tbody');
        if (tb) tb.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">Erreur : ' + (e && e.message ? e.message : e) + '</td></tr>';
    });
}
