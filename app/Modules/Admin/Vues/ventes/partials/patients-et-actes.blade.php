{{-- Les patients de la vente, et ce que chacun a fait (29/12/2026, laboratoire).
     Partagé par « Nouvelle vente » et « Modifier ».

     Le panier n'a qu'une ligne par article : l'ancienne liste « Pour » de la
     ligne ne retenait qu'un patient, même quand cinq avaient fait l'acte, et en
     pas à pas elle n'apparaissait pas à l'étape où l'on saisit les patients. Le
     choix se fait maintenant ici, comme il s'imprime : l'acte en titre, les
     patients dessous.

     Reçoit : $clients, $patientsInitiaux [{cle, nom}], $exigerActes (bool). --}}
<div class="form-group" data-pas="2">
    <label class="form-label" for="saisiePatient"><i class="fas fa-user-injured"></i> Patient(s)</label>
    <div id="etiquettesPatients" style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:6px;"></div>
    <input type="text" id="saisiePatient" list="listePatients" class="form-control" autocomplete="off"
           placeholder="Nom du patient, puis Entrée (autant que nécessaire)">
    <datalist id="listePatients">
        @foreach($clients as $client)<option value="{{ $client->nom }}" data-id="{{ $client->id }}"></option>@endforeach
    </datalist>
    <input type="hidden" name="patients_saisis" value="1">
    <div id="champsPatients"></div>
    <small style="color:var(--text-3); font-size:11px;">{{ $aidePatients }}</small>

    <div id="quiAFaitQuoi" style="display:none; margin-top:12px; border:1px solid var(--border); border-radius:10px; padding:12px;">
        <div style="font-weight:700; font-size:13px;"><i class="fas fa-vials" style="color:var(--primary);"></i> Qui a fait quoi ?</div>
        <small style="color:var(--text-3); font-size:11px;">Sous chaque acte, cochez les patients qui l'ont fait. La facture les range de la même façon.</small>
        <div id="actesDesPatients"></div>
        <div id="patientsManquants" role="alert" style="display:none; margin-top:10px; padding:8px 10px; border-radius:8px; background:#fef2f2; color:#b91c1c; font-size:12px; font-weight:600;"></div>
    </div>
</div>
<script>
// Les patients de la vente : [{cle: 'id:12' | 'nom:Kouassi Aya', nom}]
window.PATIENTS_VENTE = @json($patientsInitiaux);
(function () {
    var saisie = document.getElementById('saisiePatient');
    var liste = document.getElementById('listePatients');
    var etiquettes = document.getElementById('etiquettesPatients');
    var champs = document.getElementById('champsPatients');
    var bloc = document.getElementById('quiAFaitQuoi');
    var zoneActes = document.getElementById('actesDesPatients');
    var alerte = document.getElementById('patientsManquants');

    window.idDeLaListe = function (datalist, nom) {
        var o = Array.prototype.find.call(datalist.options, function (x) { return x.value.toLowerCase() === nom.toLowerCase(); });
        return o ? o.dataset.id : null;
    };
    // Le panier se déclare plus bas dans la page : absent au premier passage.
    function lePanier() { return typeof panier === 'undefined' ? {} : panier; }
    function garder() { if (typeof savePanier === 'function') savePanier(); }
    /** Les patients cochés d'une ligne, encore sur la vente. `patient` : anciens brouillons. */
    function coches(item) {
        var cles = Array.isArray(item.patients) ? item.patients : (item.patient ? [item.patient] : []);
        return cles.filter(function (c) { return window.PATIENTS_VENTE.some(function (p) { return p.cle === c; }); });
    }
    function exige() {
        var etape = document.getElementById('etapeInput');
        return etape ? etape.value === 'Facture' : @json((bool) $exigerActes);
    }

    function dessinerPatients() {
        etiquettes.innerHTML = ''; champs.innerHTML = '';
        window.PATIENTS_VENTE.forEach(function (p, i) {
            var t = document.createElement('span');
            t.style.cssText = 'display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:20px;background:var(--bg3);border:1px solid var(--border);font-size:12.5px;font-weight:600;';
            t.textContent = p.nom + (p.cle.indexOf('nom:') === 0 ? ' (nouveau)' : '');
            var x = document.createElement('button'); x.type = 'button'; x.textContent = '✕'; x.setAttribute('aria-label', 'Retirer ' + p.nom);
            x.style.cssText = 'border:0;background:none;cursor:pointer;color:var(--text-3);font-size:12px;padding:0;';
            x.onclick = function () { window.PATIENTS_VENTE.splice(i, 1); dessinerPatients(); };
            t.appendChild(x); etiquettes.appendChild(t);
            var h = document.createElement('input'); h.type = 'hidden'; h.name = 'patients[]'; h.value = p.cle; champs.appendChild(h);
        });
        window.majQuiAFaitQuoi();
    }

    /** Les champs envoyés : articles[rang][patients][], au même rang que les autres. */
    function poserLesChamps() {
        var form = document.getElementById('formVente');
        form.querySelectorAll('input.patient-de-ligne').forEach(function (e) { e.remove(); });
        var contenu = lePanier();
        Object.keys(contenu).forEach(function (id, rang) {
            coches(contenu[id]).forEach(function (cle) {
                var h = document.createElement('input');
                h.type = 'hidden'; h.className = 'patient-de-ligne'; h.name = 'articles[' + rang + '][patients][]'; h.value = cle;
                form.appendChild(h);
            });
        });
    }

    /** Ce que la facture ne dit pas encore, ou null. Le serveur vérifie la même chose. */
    window.patientsSansActe = function () {
        var contenu = lePanier(), ids = Object.keys(contenu);
        if (!exige() || window.PATIENTS_VENTE.length < 2 || !ids.length) return null;
        var faits = [], vides = [];
        ids.forEach(function (id) { var c = coches(contenu[id]); faits = faits.concat(c); if (!c.length) vides.push(contenu[id].nom); });
        if (!faits.length && ids.length === 1 && parseFloat(contenu[ids[0]].qte) >= window.PATIENTS_VENTE.length) return null;
        if (vides.length) return 'Cochez qui a fait : ' + vides.join(', ') + '.';
        var oublies = window.PATIENTS_VENTE.filter(function (p) { return faits.indexOf(p.cle) < 0; }).map(function (p) { return p.nom; });
        return oublies.length ? 'Aucun acte coché pour : ' + oublies.join(', ') + '.' : null;
    };
    window.montrerPatientsSansActe = function () {
        var manque = window.patientsSansActe();
        alerte.textContent = manque || '';
        alerte.style.display = manque ? 'block' : 'none';
        return manque;
    };

    function remarque(item) {
        var c = coches(item), n = window.PATIENTS_VENTE.length, qte = parseFloat(item.qte) || 0;
        if (!c.length) {
            return Object.keys(lePanier()).length === 1 && qte >= n
                ? 'Rien de coché : l\'acte sera rangé sous tous les patients.' : 'Personne n\'est coché.';
        }
        return c.length > qte ? c.length + ' patients cochés pour une quantité de ' + qte + ' : vérifiez la quantité.' : '';
    }

    window.majQuiAFaitQuoi = function () {
        var contenu = lePanier(), ids = Object.keys(contenu);
        poserLesChamps();
        bloc.style.display = window.PATIENTS_VENTE.length > 1 && ids.length ? 'block' : 'none';
        zoneActes.innerHTML = '';
        if (bloc.style.display === 'none') { alerte.style.display = 'none'; return; }
        ids.forEach(function (id) {
            var item = contenu[id];
            var acte = document.createElement('fieldset');
            acte.style.cssText = 'border:0;padding:0;margin:12px 0 0;min-width:0;';
            var titre = document.createElement('legend');
            titre.style.cssText = 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:0;font-size:12.5px;font-weight:800;color:var(--primary);text-transform:uppercase;';
            titre.textContent = item.nom + ' × ' + item.qte;
            var tous = document.createElement('button');
            tous.type = 'button'; tous.className = 'btn btn-outline btn-sm'; tous.textContent = 'Tous';
            tous.style.cssText = 'padding:2px 8px;font-size:11px;';
            tous.onclick = function () { item.patients = window.PATIENTS_VENTE.map(function (p) { return p.cle; }); garder(); window.majQuiAFaitQuoi(); };
            titre.appendChild(tous); acte.appendChild(titre);
            var note = document.createElement('div');
            note.style.cssText = 'font-size:11px;color:#b45309;margin-top:2px;';
            note.textContent = remarque(item);
            window.PATIENTS_VENTE.forEach(function (p) {
                var l = document.createElement('label');
                l.style.cssText = 'display:flex;align-items:center;gap:8px;padding:4px 0 4px 8px;font-size:13px;cursor:pointer;';
                var b = document.createElement('input');
                b.type = 'checkbox'; b.checked = coches(item).indexOf(p.cle) >= 0;
                b.onchange = function () {
                    var c = coches(item).filter(function (x) { return x !== p.cle; });
                    if (b.checked) c.push(p.cle);
                    // Dans l'ordre de saisie des patients, comme sur la facture.
                    item.patients = window.PATIENTS_VENTE.map(function (x) { return x.cle; }).filter(function (x) { return c.indexOf(x) >= 0; });
                    garder(); poserLesChamps(); note.textContent = remarque(item);
                    if (alerte.style.display === 'block') window.montrerPatientsSansActe();
                };
                l.appendChild(b); l.appendChild(document.createTextNode(p.nom)); acte.appendChild(l);
            });
            acte.appendChild(note); zoneActes.appendChild(acte);
        });
        if (alerte.style.display === 'block') window.montrerPatientsSansActe();
    };

    function ajouter() {
        var nom = saisie.value.trim().replace(/\s+/g, ' ');
        if (!nom) return;
        var id = window.idDeLaListe(liste, nom);
        var cle = id ? 'id:' + id : 'nom:' + nom;
        if (!window.PATIENTS_VENTE.some(function (p) { return p.cle.toLowerCase() === cle.toLowerCase(); })) window.PATIENTS_VENTE.push({ cle: cle, nom: nom });
        saisie.value = ''; dessinerPatients();
    }
    window.ajouterPatientVente = function (cle, nom) {
        if (!window.PATIENTS_VENTE.some(function (p) { return p.cle === cle; })) window.PATIENTS_VENTE.push({ cle: cle, nom: nom });
        dessinerPatients();
    };
    saisie.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); ajouter(); } });
    saisie.addEventListener('change', function () { if (window.idDeLaListe(liste, saisie.value.trim())) ajouter(); });
    saisie.addEventListener('blur', ajouter);

    // Avant l'envoi : dire ce qui manque ici, sans perdre la saisie.
    document.getElementById('formVente').addEventListener('submit', function (e) {
        var form = e.currentTarget;
        if (form.classList.contains('vente-pas-a-pas') && form.dataset.pasCourant !== '4') return;
        if (!window.montrerPatientsSansActe()) return;
        e.preventDefault(); e.stopImmediatePropagation();
        if (form.classList.contains('vente-pas-a-pas') && typeof allerEtape === 'function') allerEtape(2);
        bloc.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, true);

    dessinerPatients();
    document.addEventListener('DOMContentLoaded', function () { window.majQuiAFaitQuoi(); });
})();
</script>
