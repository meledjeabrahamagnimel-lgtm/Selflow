<?php

namespace Tests\Feature;

use App\Modules\Admin\Modeles\BrouillonVente;
use App\Modules\Admin\Modeles\Client;
use App\Modules\Admin\Modeles\Entreprise;
use App\Modules\Admin\Modeles\PointDeVente;
use App\Modules\Admin\Modeles\Produit;
use App\Modules\Admin\Modeles\Vente;
use App\Modules\Admin\Modeles\VenteDetail;
use App\Modules\Admin\Modeles\VentePatient;
use App\Modules\Admin\Services\PatientsDesVentesService;
use App\Modules\Authentification\Modeles\Utilisateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Qui a fait quel acte (29/12/2026) : plusieurs patients pour un même acte,
 * modification, brouillon, devis, et reprise des anciennes factures.
 */
class PatientsParActeTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $labo;
    private PointDeVente $site;
    private Utilisateur $admin;
    private Client $clinique;
    private Client $aya;
    private Client $ali;
    private Client $eva;
    private Produit $nfs;
    private Produit $glycemie;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->labo, $this->site, $this->admin] = $this->laboratoire('Labo Biologie', 'labo@x.ci');
        $this->clinique = Client::create(['entreprise_id' => $this->labo->id, 'nom' => 'Clinique Sainte Anne']);
        $this->clinique->forceFill(['est_apporteur' => true])->save();
        foreach (['aya' => 'Kouassi Aya', 'ali' => 'Koné Ali', 'eva' => 'Yao Eva'] as $champ => $nom) {
            $this->{$champ} = Client::create(['entreprise_id' => $this->labo->id, 'nom' => $nom]);
        }
        $this->nfs = $this->acte('NFS', 'Numération', 5000);
        $this->glycemie = $this->acte('GLY', 'Glycémie', 2000);
    }

    private function laboratoire(string $nom, string $courriel): array
    {
        $labo = Entreprise::create(['nom' => $nom, 'modules_actifs' => ['principal', 'ventes', 'tiers', 'produits']]);
        $labo->forceFill(['attributions' => ['apporteurs']])->save();
        $site = PointDeVente::create(['entreprise_id' => $labo->id, 'nom' => 'Plateau', 'ville' => 'Abidjan', 'commune' => 'Plateau']);
        $admin = Utilisateur::create(['nom' => 'B', 'prenom' => 'A', 'email' => $courriel, 'password' => bcrypt('x'), 'role' => 'admin', 'statut' => 'actif',
            'entreprise_id' => $labo->id, 'point_de_vente_id' => $site->id]);

        return [$labo, $site, $admin];
    }

    private function acte(string $ref, string $nom, int $prix): Produit
    {
        return Produit::create(['entreprise_id' => $this->labo->id, 'reference' => $ref, 'nom' => $nom, 'type' => 'service',
            'unite' => 'u', 'prix_achat' => 0, 'prix_vente' => $prix, 'taux_tva' => 0]);
    }

    private function ligne(Produit $p, float $qte, array $patients = []): array
    {
        return ['produit_id' => $p->id, 'quantite' => $qte, 'unite' => 'u', 'patients' => array_map(fn ($c) => 'id:' . $c->id, $patients)];
    }

    private function vendre(array $champs): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['point_de_vente_actif_id' => $this->site->id])
            ->post(route('admin.ventes.enregistrer'), array_merge(['date_vente' => now()->toDateString(), 'mode_paiement' => 'Crédit', 'etape' => 'Facture'], $champs));
    }

    private function cles(Client ...$clients): array
    {
        return array_map(fn ($c) => 'id:' . $c->id, $clients);
    }

    /** @return array<string, array<int, string>> acte => patients */
    private function rangement(Vente $vente): array
    {
        return collect(VentePatient::parActe($vente->id))->mapWithKeys(fn ($a) => [$a['acte'] => $a['patients']])->all();
    }

    /** Une facture d'avant : ses patients sont connus, ses lignes ne disent rien. */
    private function ancienne(array $lignes, array $patients, array $plus = [], ?PointDeVente $site = null): Vente
    {
        $ttc = collect($lignes)->sum(fn ($l) => $l[0]->prix_vente * $l[1]);
        $vente = Vente::create($plus + ['point_de_vente_id' => ($site ?? $this->site)->id, 'client_id' => $this->clinique->id, 'apporteur_id' => $this->clinique->id,
            'beneficiaire_id' => $patients[0]->id ?? null, 'numero_facture' => 'ANC-' . uniqid(), 'date_vente' => '2025-11-03', 'mode_paiement' => 'Crédit',
            'montant_ht' => $ttc, 'montant_tva' => 0, 'montant_ttc' => $ttc, 'statut' => 'Crédit', 'etape' => 'Facture']);
        foreach ($lignes as [$p, $qte]) {
            VenteDetail::create(['vente_id' => $vente->id, 'produit_id' => $p->id, 'quantite' => $qte, 'unite' => 'u', 'prix_unitaire' => $p->prix_vente,
                'montant_tva' => 0, 'montant_ttc' => $p->prix_vente * $qte]);
        }
        foreach ($patients as $c) {
            VentePatient::create(['vente_id' => $vente->id, 'client_id' => $c->id]);
        }

        return $vente;
    }

    // ── La saisie ──

    public function test_plusieurs_patients_pour_un_meme_acte_sur_une_seule_ligne(): void
    {
        $this->vendre(['prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali, $this->eva), 'articles' => [
            $this->ligne($this->nfs, 3, [$this->aya, $this->ali, $this->eva]),
            $this->ligne($this->glycemie, 1, [$this->ali]),
        ]])->assertSessionMissing('error')->assertSessionHasNoErrors();

        $vente = Vente::sole();
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali', 'Yao Eva'], 'Glycémie' => ['Koné Ali']], $this->rangement($vente));
        $this->assertSame(2, $vente->details()->count(), 'La facture garde ses deux lignes : la FNE ne change pas.');
        $this->assertEqualsWithDelta(17000, (float) $vente->montant_ttc, 0.001);

        $detail = collect(VentePatient::detailPour($vente->id))->keyBy('nom');
        $this->assertEqualsWithDelta(7000, $detail['Koné Ali']['total'], 0.001);
        $this->assertSame(2, $detail['Koné Ali']['lignes']);

        $this->get(route('admin.ventes.imprimer', $vente))->assertOk()->assertSee('Yao Eva')->assertSee('Patients par acte');
        $this->get(route('admin.ventes.pdf', $vente))->assertOk();
    }

    public function test_un_acte_ou_un_patient_oublie_se_dit_avant_la_facture(): void
    {
        $base = ['prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali)];

        $this->vendre($base + ['articles' => [$this->ligne($this->nfs, 1, [$this->aya]), $this->ligne($this->glycemie, 1)]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Glycémie'));
        $this->vendre($base + ['articles' => [$this->ligne($this->nfs, 1, [$this->aya]), $this->ligne($this->glycemie, 1, [$this->aya])]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Koné Ali'));
        $this->assertSame(0, Vente::count());

        // Un seul acte, deux fois, deux patients : pas de question à poser.
        $this->vendre($base + ['articles' => [$this->ligne($this->nfs, 2)]])->assertSessionMissing('error');
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali']], $this->rangement(Vente::sole()));
    }

    public function test_un_devis_n_exige_rien_et_sa_facture_garde_les_patients(): void
    {
        $this->vendre(['etape' => 'Devis', 'prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali),
            'articles' => [$this->ligne($this->nfs, 2, [$this->aya, $this->ali]), $this->ligne($this->glycemie, 1)]])->assertSessionMissing('error');
        $devis = Vente::sole();
        $this->post(route('admin.ventes.convertir.commande', $devis));

        $commande = Vente::where('etape', 'Bon de commande')->sole();
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali']], $this->rangement($commande));
        $this->assertSame([$this->aya->id, $this->ali->id], PatientsDesVentesService::patients($commande->id));

        $this->post(route('admin.ventes.convertir.facture', $commande), ['mode_paiement' => 'Crédit']);
        $facture = Vente::where('etape', 'Facture')->first();
        if ($facture) {
            $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali']], $this->rangement($facture));
        }
    }

    public function test_sans_prestataire_l_acte_partage_va_sur_la_facture_de_chacun(): void
    {
        $this->vendre(['patients' => $this->cles($this->aya, $this->ali), 'articles' => [
            $this->ligne($this->nfs, 2, [$this->aya, $this->ali]), $this->ligne($this->glycemie, 1, [$this->ali]),
        ]])->assertSessionHas('succes', fn ($m) => str_contains($m, '2 facture(s)'));
        $this->assertEqualsCanonicalizing([5000.0, 7000.0], Vente::pluck('montant_ttc')->map(fn ($m) => (float) $m)->all());

        $this->vendre(['patients' => $this->cles($this->aya, $this->ali), 'articles' => [$this->ligne($this->nfs, 3, [$this->aya, $this->ali])]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'une quantité par patient'));
        $this->assertSame(2, Vente::count());
    }

    public function test_modifier_la_facture_garde_les_patients(): void
    {
        $this->vendre(['prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali), 'articles' => [
            $this->ligne($this->nfs, 2, [$this->aya, $this->ali]), $this->ligne($this->glycemie, 1, [$this->ali])]]);
        $vente = Vente::sole();
        $this->get(route('admin.ventes.modifier', $vente))->assertOk()->assertSee('Qui a fait quoi')->assertSee('id:' . $this->ali->id, false);
        $commun = ['date_vente' => now()->toDateString(), 'mode_paiement' => 'Crédit', 'apporteur_id' => $this->clinique->id];

        // Un écran qui n'en parle pas ne les efface pas.
        $this->put(route('admin.ventes.modifier.enregistrer', $vente), $commun + ['client_id' => $this->aya->id, 'articles' => [
            ['produit_id' => $this->nfs->id, 'quantite' => 2, 'unite' => 'u'], ['produit_id' => $this->glycemie->id, 'quantite' => 1, 'unite' => 'u']]])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali'], 'Glycémie' => ['Koné Ali']], $this->rangement($vente));

        // L'écran « Modifier » les change.
        $this->put(route('admin.ventes.modifier.enregistrer', $vente), $commun + ['patients_saisis' => 1, 'patients' => $this->cles($this->aya, $this->eva), 'articles' => [
            $this->ligne($this->nfs, 2, [$this->aya, $this->eva]), $this->ligne($this->glycemie, 1, [$this->eva])]])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Yao Eva'], 'Glycémie' => ['Yao Eva']], $this->rangement($vente));
        $this->assertSame([$this->aya->id, $this->eva->id], PatientsDesVentesService::patients($vente->id));
        $this->assertSame(2, DB::table('vente_detail_patients')->count(), 'Les partages des lignes effacées sont partis avec elles.');
    }

    public function test_le_brouillon_facture_d_un_clic_garde_payeur_et_patients(): void
    {
        $panier = [$this->nfs->id => ['nom' => 'Numération', 'prix' => 5000, 'qte' => 2, 'patients' => $this->cles($this->aya, $this->ali)],
            $this->glycemie->id => ['nom' => 'Glycémie', 'prix' => 2000, 'qte' => 1, 'patient' => 'id:' . $this->ali->id]];
        $brouillon = BrouillonVente::create(['entreprise_id' => $this->labo->id, 'point_de_vente_id' => $this->site->id, 'utilisateur_id' => $this->admin->id,
            'libelle' => 'x', 'total' => 12000, 'lignes' => 2, 'donnees' => ['prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali),
                'mode_paiement' => 'Crédit', 'date_vente' => now()->toDateString(), 'panier' => $panier]]);

        $this->actingAs($this->admin)->withSession(['point_de_vente_actif_id' => $this->site->id])
            ->post(route('admin.ventes.brouillons.facturer', $brouillon))->assertSessionHas('succes');

        $vente = Vente::sole();
        $this->assertSame($this->clinique->id, (int) $vente->client_id);
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali'], 'Glycémie' => ['Koné Ali']], $this->rangement($vente));

        $this->post(route('admin.ventes.dupliquer', $vente));
        $copie = BrouillonVente::latest('id')->first()->donnees;
        $this->assertSame($this->cles($this->aya, $this->ali), $copie['patients']);
        $this->assertSame($this->cles($this->aya, $this->ali), $copie['panier'][$this->nfs->id]['patients']);
    }

    public function test_deux_patients_du_meme_nom_restent_deux(): void
    {
        $homonyme = Client::create(['entreprise_id' => $this->labo->id, 'nom' => 'Kouassi Aya']);
        $vente = $this->ancienne([[$this->nfs, 2]], [$this->aya, $homonyme]);
        PatientsDesVentesService::ecrireLeDeduit($vente);
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Kouassi Aya']], $this->rangement($vente));
    }

    // ── Les anciennes factures ──

    public function test_la_commande_constate_puis_rattache_seulement_le_certain(): void
    {
        $seul = $this->ancienne([[$this->nfs, 1], [$this->glycemie, 1]], [$this->aya], ['normalise' => true, 'numero_fne' => 'FNE-1']);
        $unActe = $this->ancienne([[$this->nfs, 3]], [$this->aya, $this->ali, $this->eva]);
        $flou = $this->ancienne([[$this->nfs, 1], [$this->glycemie, 1]], [$this->aya, $this->ali]);
        $trop = $this->ancienne([[$this->nfs, 1]], [$this->aya, $this->ali]);
        $change = $this->ancienne([[$this->nfs, 1]], [$this->aya], ['beneficiaire_id' => $this->eva->id]);
        // Rattachée en partie : les noms restent tous sur le document.
        $partie = $this->ancienne([[$this->nfs, 1], [$this->glycemie, 1]], [$this->aya, $this->ali]);
        PatientsDesVentesService::affecter($partie->details()->first()->id, [$this->aya->id]);
        $this->assertSame(['Koné Ali'], VentePatient::sansActe($partie->id));

        [, $autreSite] = $this->laboratoire('Autre Labo', 'autre@x.ci');
        $ailleurs = $this->ancienne([[$this->nfs, 1]], [$this->aya], [], $autreSite);

        $avant = fn () => [DB::table('ventes')->orderBy('id')->get()->toJson(), DB::table('vente_details')->orderBy('id')->get()->map(fn ($d) => collect($d)->except('patient_id'))->toJson()];
        $photo = $avant();
        $lien = fn () => DB::table('vente_details')->whereNotNull('patient_id')->count() + DB::table('vente_detail_patients')->count();
        $liens = $lien();

        $this->artisan('selflow:patients-des-factures', ['entreprise' => ['biologie']])
            ->expectsOutputToContain('Mode APERÇU')->expectsOutputToContain($flou->numero_facture)
            ->doesntExpectOutputToContain('Kouassi')->doesntExpectOutputToContain('Glycémie')->assertSuccessful();
        $this->assertSame($liens, $lien(), 'L\'aperçu n\'écrit rien.');

        $this->artisan('selflow:patients-des-factures', ['entreprise' => ['biologie'], '--appliquer' => true])
            ->expectsOutputToContain('2 facture(s) rattachée(s)')->assertSuccessful();

        $this->assertSame(['Numération' => ['Kouassi Aya'], 'Glycémie' => ['Kouassi Aya']], $this->rangement($seul));
        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali', 'Yao Eva']], $this->rangement($unActe));
        foreach ([$flou, $trop, $change, $ailleurs] as $intacte) {
            $this->assertSame([], $this->rangement($intacte), 'Ce qui ne se déduit pas, ou n\'est pas de cette entreprise, reste intact.');
        }
        $this->assertSame($photo, $avant(), 'Ni montant, ni ligne, ni numéro, ni certification n\'a changé.');
        $this->assertEqualsCanonicalizing([$flou->id, $trop->id, $change->id, $partie->id],
            PatientsDesVentesService::requeteACompleter($this->labo->id)->pluck('id')->all());

        // Une seconde fois : plus rien à écrire.
        $this->artisan('selflow:patients-des-factures', ['entreprise' => ['biologie'], '--appliquer' => true])->expectsOutputToContain('0 facture(s)');
    }

    public function test_un_nom_ambigu_ne_choisit_pas_l_entreprise(): void
    {
        $this->laboratoire('Labo Bis', 'bis@x.ci');
        $this->artisan('selflow:patients-des-factures', ['entreprise' => ['labo'], '--appliquer' => true])
            ->expectsOutputToContain('Plusieurs entreprises')->assertFailed();
    }

    public function test_l_ecran_complete_une_facture_normalisee_d_une_autre_periode(): void
    {
        $vente = $this->ancienne([[$this->nfs, 2], [$this->glycemie, 1]], [$this->aya, $this->ali], ['normalise' => true, 'numero_fne' => 'FNE-2']);
        [$nfs, $gly] = $vente->details()->orderBy('id')->pluck('id')->all();
        $session = $this->actingAs($this->admin)->withSession(['point_de_vente_actif_id' => $this->site->id,
            'active_periode_debut' => '2026-01-01', 'active_periode_fin' => '2026-12-31']);

        $session->get(route('admin.prestataires_externes.index'))->assertOk()->assertSee('Les compléter');
        $session->get(route('admin.ventes.patients_a_completer'))->assertOk()->assertSee($vente->numero_facture);
        $session->get(route('admin.ventes.patients', $vente->uuid))->assertOk()->assertSee('Numération')->assertSee('Koné Ali');

        $photo = DB::table('ventes')->where('id', $vente->id)->first();
        $session->post(route('admin.ventes.patients.enregistrer', $vente->uuid), ['patients' => [$this->aya->id, $this->ali->id],
            'lignes' => [$nfs => [$this->aya->id, $this->ali->id], $gly => [$this->aya->id]]])->assertSessionHas('succes', fn ($m) => str_contains($m, 'chaque acte'));

        $this->assertSame(['Numération' => ['Kouassi Aya', 'Koné Ali'], 'Glycémie' => ['Kouassi Aya']], $this->rangement($vente));
        $this->assertEquals($photo, DB::table('ventes')->where('id', $vente->id)->first());
        $session->get(route('admin.ventes.patients_a_completer'))->assertOk()->assertSee('Toutes les factures disent qui a fait quoi.');

        // Ajouter un patient oublié, puis le retirer.
        $session->post(route('admin.ventes.patients.enregistrer', $vente->uuid), ['patients' => [$this->aya->id, $this->ali->id],
            'lignes' => [$nfs => [$this->aya->id, $this->ali->id], $gly => [$this->aya->id]], 'nouveau' => 'Traoré Awa'])->assertRedirect(route('admin.ventes.patients', $vente->uuid));
        $this->assertSame(['Traoré Awa'], VentePatient::sansActe($vente->id));
        $awa = Client::where('nom', 'Traoré Awa')->sole()->id;
        $session->post(route('admin.ventes.patients.enregistrer', $vente->uuid), ['patients' => [$this->aya->id, $this->ali->id, $awa], 'retirer' => [$awa],
            'lignes' => [$nfs => [$this->aya->id, $this->ali->id], $gly => [$this->aya->id]]]);
        $this->assertSame([], VentePatient::sansActe($vente->id));
    }

    public function test_une_autre_entreprise_ne_voit_ni_n_ecrit_les_patients(): void
    {
        $vente = $this->ancienne([[$this->nfs, 2], [$this->glycemie, 1]], [$this->aya, $this->ali]);
        [, , $intrus] = $this->laboratoire('Autre Labo', 'autre@x.ci');
        $this->actingAs($intrus)->get(route('admin.ventes.patients', $vente->uuid))->assertNotFound();
        $this->actingAs($intrus)->post(route('admin.ventes.patients.enregistrer', $vente->uuid), ['patients' => []])->assertNotFound();
        $this->assertCount(2, PatientsDesVentesService::patients($vente->id));

        // Un client d'ailleurs, glissé dans l'envoi, est ignoré.
        $etranger = Client::create(['entreprise_id' => $intrus->entreprise_id, 'nom' => 'Etranger']);
        $ligne = $vente->details()->first()->id;
        $this->actingAs($this->admin)->post(route('admin.ventes.patients.enregistrer', $vente->uuid),
            ['patients' => [$this->aya->id, $etranger->id], 'lignes' => [$ligne => [$etranger->id]]]);
        $this->assertSame([$this->aya->id], PatientsDesVentesService::patients($vente->id));
        $this->assertSame([], $this->rangement($vente));
    }

    public function test_sans_la_migration_l_application_tient(): void
    {
        \Illuminate\Support\Facades\Schema::drop('vente_detail_patients');
        $this->vendre(['prestataire_id' => $this->clinique->id, 'patients' => $this->cles($this->aya, $this->ali), 'articles' => [
            $this->ligne($this->nfs, 1, [$this->aya]), $this->ligne($this->glycemie, 1, [$this->ali])]])->assertSessionMissing('error');
        $vente = Vente::sole();
        $this->get(route('admin.ventes.imprimer', $vente))->assertOk();
        $this->get(route('admin.prestataires_externes.index'))->assertOk();
        $this->assertSame(['Numération' => ['Kouassi Aya'], 'Glycémie' => ['Koné Ali']], $this->rangement($vente));
    }
}
