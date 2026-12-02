function loadVentesWithTabs(c) {
    // Rendu initial : onglets + zone
    c.innerHTML =
        '<div class="fade-in space-y-4">' +
        '<div class="flex gap-2">' +
        '<button data-vtab="toutes" class="vtab px-4 py-2 rounded-lg text-sm font-semibold bg-accent text-white">Toutes</button>' +
        '<button data-vtab="comptant" class="vtab px-4 py-2 rounded-lg text-sm font-semibold bg-slate-200 text-slate-700">Comptant uniquement</button>' +
        '</div>' +
        '<div id="ventes-tab-content"></div>' +
        '</div>';

    var target = document.getElementById('ventes-tab-content');

    function activate(tab) {
        document.querySelectorAll('.vtab').forEach(function(b) {
            b.className = 'vtab px-4 py-2 rounded-lg text-sm font-semibold ' +
                (b.getAttribute('data-vtab') === tab ? 'bg-accent text-white' : 'bg-slate-200 text-slate-700');
        });
        target.innerHTML = '<div style="text-align:center;padding:40px"><div style="width:28px;height:28px;border:3px solid #e2e8f0;border-top-color:#0066ff;border-radius:50%;animation:spin 0.8s linear infinite;margin:0 auto"></div></div>';
        try {
            if (tab === 'comptant' && typeof loadComptant === 'function') {
                loadComptant(target);
            } else if (typeof loadVentes === 'function') {
                loadVentes(target);
            } else {
                target.innerHTML = '<div class="panel text-center py-12"><p class="text-muted">Fonction de chargement indisponible.</p></div>';
            }
        } catch (e) {
            target.innerHTML = '<div class="panel text-center py-12"><p class="text-muted">Erreur : ' + (e && e.message ? e.message : e) + '</p></div>';
        }
    }

    document.querySelectorAll('.vtab').forEach(function(b) {
        b.onclick = function() { activate(this.getAttribute('data-vtab')); };
    });

    activate('toutes');
}
